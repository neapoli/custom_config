<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\File\FileExists;
use Drupal\file\Entity\File;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;

/**
 * Mancata redazione della programmazione (obbligo 9575): comunicazioni annuali.
 *
 * Chi non redige il programma triennale dei lavori pubblici per assenza di lavori, o
 * quello degli acquisti di beni e servizi per assenza di acquisti, ne dà comunicazione
 * in "Amministrazione trasparente" (D.Lgs. 36/2023, allegato I.5, art. 5, c. 8, e art. 7,
 * c. 4; delibera ANAC 264/2023, all. 1). I programmi riguardano i lavori da 150.000 euro
 * e gli acquisti da 140.000 euro (art. 37, cc. 2-3, e art. 50, c. 1, lett. a-b).
 *
 * Ogni anno, dal 10 gennaio, il cron rigenera i due PDF con la tabella delle annualità
 * (dalla prima impostata all'anno in corso, ciascuna con il suo triennio) e li sostituisce
 * nel documento della voce, con una nuova revisione: riproduzione del modulo PASW
 * at_programmazione_triennale. Si spegne dalle impostazioni, per esempio nell'anno in
 * cui la scuola redige un programma (che va pubblicato al posto della comunicazione).
 */
class MancataProgrammazione {

  const OBBLIGO = 9575;

  const STATO = 'custom_config_keryx.mancata_programmazione';

  const PREFISSO = 'comunicazione-mancata-programmazione-';

  /**
   * Testi dei due prospetti (come su PASW).
   */
  protected static function prospetti(): array {
    return [
      'lavori' => [
        'titolo' => 'COMUNICAZIONE RELATIVA ALLA PROGRAMMAZIONE TRIENNALE DEI LAVORI PUBBLICI',
        'sottotitolo' => 'Mancata redazione del programma triennale dei lavori pubblici',
        'testo' => "@ente rende noto che, per le annualità sotto indicate, non è stato redatto il programma triennale dei lavori pubblici, non essendo stati previsti interventi di importo pari o superiore alla soglia di € 150.000 prevista dall'art. 37 del D.Lgs. 36/2023.",
        'riferimento' => 'Art. 37 del D.Lgs. 36/2023 – Allegato I.5, art. 5, c. 8',
        'allegato' => 'Comunicazione di mancata redazione del programma triennale dei lavori pubblici – annualità',
      ],
      'acquisti' => [
        'titolo' => 'COMUNICAZIONE RELATIVA ALLA PROGRAMMAZIONE TRIENNALE DEGLI ACQUISTI DI BENI E SERVIZI',
        'sottotitolo' => 'Mancata redazione del programma triennale degli acquisti di beni e servizi',
        'testo' => "@ente rende noto che, per le annualità sotto indicate, non è stato redatto il programma triennale degli acquisti di beni e servizi, non essendo stati previsti acquisti di importo pari o superiore alla soglia di € 140.000 prevista dall'art. 37 del D.Lgs. 36/2023.",
        'riferimento' => 'Art. 37 del D.Lgs. 36/2023 – Allegato I.5, art. 7, c. 4',
        'allegato' => 'Comunicazione di mancata redazione del programma triennale degli acquisti di beni e servizi – annualità',
      ],
    ];
  }

  /**
   * Impostazioni, con i valori predefiniti.
   */
  public static function impostazioni(): array {
    $config = \Drupal::config('custom_config_keryx.settings');
    return [
      'lavori' => $config->get('mancata_programmazione_lavori') ?? TRUE,
      'acquisti' => $config->get('mancata_programmazione_acquisti') ?? TRUE,
      'dal' => (int) ($config->get('mancata_programmazione_dal') ?: 2024),
      'ente' => trim((string) $config->get('mancata_programmazione_ente')) ?: (string) \Drupal::config('system.site')->get('name'),
    ];
  }

  /**
   * Cron: una volta all'anno, dal 10 gennaio.
   */
  public static function cron(): void {
    $imp = static::impostazioni();
    if (!$imp['lavori'] && !$imp['acquisti']) {
      return;
    }
    $oggi = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Rome'));
    $anno = (int) $oggi->format('Y');
    if ($oggi->format('md') < '0110' || $anno < $imp['dal']) {
      return;
    }
    $stato = \Drupal::state()->get(static::STATO) ?? [];
    if (($stato['anno'] ?? 0) >= $anno) {
      return;
    }
    // Ultimo tentativo non riuscito: riprova una volta al giorno.
    if (!empty($stato['errore']) && $oggi->format('Y-m-d') === date('Y-m-d', $stato['data'] ?? 0)) {
      return;
    }
    static::genera($anno);
  }

  /**
   * Genera i PDF fino all'annualità indicata e aggiorna il documento.
   *
   * @return string
   *   L'esito, per il messaggio e il log.
   */
  public static function genera(int $anno): string {
    $imp = static::impostazioni();
    $logger = \Drupal::logger('custom_config_keryx');
    try {
      $node = static::documento();
      $pdf = [];
      foreach (static::prospetti() as $chiave => $p) {
        if ($imp[$chiave]) {
          $pdf[$chiave] = static::pdf($p, $imp['ente'], $imp['dal'], $anno);
        }
      }
      if (!$pdf) {
        return (string) t('Mancata redazione della programmazione: nessuna comunicazione attiva.');
      }
      $periodo = $imp['dal'] < $anno ? $imp['dal'] . '-' . $anno : (string) $anno;
      $nuovi = [];
      $definizione = $node->getFieldDefinition('field_allegati');
      $cartella = $definizione->getSetting('uri_scheme') . '://' . \Drupal::token()->replace((string) $definizione->getSetting('file_directory'));
      \Drupal::service('file_system')->prepareDirectory($cartella, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY);
      foreach ($pdf as $chiave => $dati) {
        $file = \Drupal::service('file.repository')->writeData($dati, $cartella . '/' . static::PREFISSO . $chiave . '-' . $periodo . '.pdf', FileExists::Rename);
        $file->setPermanent();
        $file->save();
        $nuovi[] = ['target_id' => $file->id(), 'display' => 1, 'description' => static::prospetti()[$chiave]['allegato'] . ' ' . str_replace('-', '–', $periodo)];
      }
      // Gli altri allegati del documento restano, dopo le comunicazioni.
      foreach ($node->get('field_allegati') as $item) {
        if ($item->entity && !str_starts_with($item->entity->getFilename(), static::PREFISSO)) {
          $nuovi[] = $item->getValue();
        }
      }
      $quali = count($pdf) === 2 ? 'dei programmi triennali dei lavori e degli acquisti' : ($imp['lavori'] ? 'del programma triennale dei lavori pubblici' : 'del programma triennale degli acquisti di beni e servizi');
      $node->setTitle('Comunicazione di mancata redazione ' . $quali . ' - annualità ' . $periodo);
      $node->set('field_allegati', $nuovi);
      $motivi = [];
      if ($imp['lavori']) {
        $motivi[] = t('il programma triennale dei lavori pubblici, non essendo previsti lavori di importo pari o superiore a 150.000 euro');
      }
      if ($imp['acquisti']) {
        $motivi[] = t('il programma triennale degli acquisti di beni e servizi, non essendo previsti acquisti di importo pari o superiore a 140.000 euro');
      }
      $node->set('body', [
        'value' => '<p>' . t("L'Istituto non ha redatto, per le annualità @periodo, @motivi (D.Lgs. 36/2023, art. 37, cc. 2-3; allegato I.5, art. 5, c. 8, e art. 7, c. 4).", [
          '@periodo' => str_replace('-', '–', $periodo),
          '@motivi' => implode(t(', né '), $motivi),
        ]) . '</p>',
        'format' => $node->get('body')->format ?: 'bootstrap_italia_2',
      ]);
      // Cinque anni dal 1° gennaio successivo all'ultima annualità (D.Lgs. 33/2013, art. 8, c. 3).
      if ($node->hasField('field_data_oblio')) {
        $node->set('field_data_oblio', ($anno + 5) . '-12-31T23:00:00');
      }
      $node->setPublished();
      $node->setNewRevision(TRUE);
      $node->setRevisionCreationTime(\Drupal::time()->getRequestTime());
      $node->setRevisionLogMessage((string) t('Comunicazioni di mancata redazione della programmazione rigenerate per le annualità @periodo (aggiornamento annuale automatico).', ['@periodo' => $periodo]));
      $node->save();
      \Drupal::state()->set(static::STATO, ['anno' => $anno, 'data' => time(), 'nid' => (int) $node->id()]);
      $esito = (string) t('Mancata redazione della programmazione: comunicazioni aggiornate fino all\'annualità @anno (documento @nid).', ['@anno' => $anno, '@nid' => $node->id()]);
      $logger->notice($esito);
      return $esito;
    }
    catch (\Throwable $e) {
      $stato = \Drupal::state()->get(static::STATO) ?? [];
      \Drupal::state()->set(static::STATO, ['errore' => $e->getMessage(), 'data' => time()] + $stato);
      $logger->error('Mancata redazione della programmazione: aggiornamento non riuscito: @msg', ['@msg' => $e->getMessage()]);
      return (string) t('Mancata redazione della programmazione: aggiornamento non riuscito (@msg).', ['@msg' => $e->getMessage()]);
    }
  }

  /**
   * Il documento della voce: l'ultimo usato, o il più recente collegato, o uno nuovo.
   */
  protected static function documento(): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $nid = (\Drupal::state()->get(static::STATO) ?? [])['nid'] ?? NULL;
    $node = $nid ? $storage->load($nid) : NULL;
    if (!$node) {
      $nids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'documento')
        ->condition('field_obbligo_di_pubblicazione', static::OBBLIGO)
        ->sort('changed', 'DESC')->range(0, 1)->execute();
      $node = $nids ? $storage->load(reset($nids)) : NULL;
    }
    if (!$node) {
      $tipologia = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['vid' => 'tipologia_documenti', 'name' => 'Dati di trasparenza']);
      $node = Node::create([
        'type' => 'documento',
        'title' => 'Comunicazione di mancata redazione della programmazione',
        'uid' => 1,
        'field_obbligo_di_pubblicazione' => static::OBBLIGO,
        'field_tipologia_documento' => $tipologia ? reset($tipologia)->id() : NULL,
      ]);
    }
    return $node;
  }

  /**
   * Prospetto in PDF (PostScript convertito con Ghostscript, come su PASW).
   */
  protected static function pdf(array $p, string $ente, int $dal, int $anno): string {
    $gs = (new \Symfony\Component\Process\ExecutableFinder())->find('gs') ?: (is_executable('/bin/gs') ? '/bin/gs' : NULL);
    if (!$gs) {
      throw new \RuntimeException('Ghostscript (gs) non disponibile sul server.');
    }
    $testo = function (string $valore): string {
      $glifi = [
        'à' => 'agrave', 'è' => 'egrave', 'é' => 'eacute', 'ì' => 'igrave', 'ò' => 'ograve', 'ù' => 'ugrave',
        'À' => 'Agrave', 'È' => 'Egrave', 'É' => 'Eacute', 'Ì' => 'Igrave', 'Ò' => 'Ograve', 'Ù' => 'Ugrave',
        '€' => 'Euro', '–' => 'endash', '’' => 'quoteright', '°' => 'degree',
      ];
      $out = '';
      foreach (preg_split('/([àèéìòùÀÈÉÌÒÙ€–’°])/u', $valore, -1, PREG_SPLIT_DELIM_CAPTURE) as $parte) {
        if (isset($glifi[$parte])) {
          $out .= '/' . $glifi[$parte] . ' glyphshow ';
        }
        elseif ($parte !== '') {
          $out .= '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $parte) . ') show ';
        }
      }
      return $out;
    };
    $ps = "%!PS-Adobe-3.0\n<< /PageSize [595 842] >> setpagedevice\n";
    $y = 790;
    $riga = function (string $linea, string $font = 'Helvetica', int $corpo = 11, int $passo = 19) use (&$ps, &$y, $testo) {
      if ($y < 80) {
        $ps .= "showpage\n";
        $y = 790;
      }
      $ps .= '/' . $font . ' findfont ' . $corpo . ' scalefont setfont 54 ' . $y . ' moveto ' . $testo($linea) . "\n";
      $y -= $passo;
    };
    $a_capo = function (string $s, int $max) {
      $righe = [];
      $linea = '';
      foreach (preg_split('/\s+/u', trim($s)) as $parola) {
        $prova = trim($linea . ' ' . $parola);
        if (mb_strlen($prova) > $max && $linea !== '') {
          $righe[] = $linea;
          $linea = $parola;
        }
        else {
          $linea = $prova;
        }
      }
      if ($linea !== '') {
        $righe[] = $linea;
      }
      return $righe;
    };
    $riga(mb_strtoupper($ente), 'Helvetica-Bold', 12, 27);
    foreach ($a_capo($p['titolo'], 68) as $l) {
      $riga($l, 'Helvetica-Bold', 10, 17);
    }
    $y -= 10;
    $riga($p['riferimento'], 'Helvetica', 11, 30);
    $riga($p['sottotitolo'], 'Helvetica-Bold', 11, 28);
    // "L'Istituto Comprensivo di …" come su PASW; altri nomi così come sono.
    $soggetto = preg_match('/^Istitut/u', $ente) ? "L'" . $ente : $ente;
    foreach ($a_capo(str_replace('@ente', $soggetto, $p['testo']), 81) as $l) {
      $riga($l, 'Helvetica', 10, 16);
    }
    $y -= 22;
    $riga('Annualità di riferimento', 'Helvetica-Bold', 11, 28);
    $cella = function (string $sx, string $dx, bool $intestazione = FALSE) use (&$ps, &$y, $testo) {
      if ($y < 80) {
        $ps .= "showpage\n";
        $y = 790;
      }
      $alto = $y + 9;
      $basso = $y - 15;
      $ps .= "0.65 setgray 0.5 setlinewidth newpath 54 $alto moveto 541 $alto lineto 541 $basso lineto 54 $basso lineto closepath stroke\n";
      $ps .= "newpath 185 $alto moveto 185 $basso lineto stroke 0 setgray\n";
      $ps .= '/' . ($intestazione ? 'Helvetica-Bold' : 'Helvetica') . ' findfont 10 scalefont setfont 65 ' . $y . ' moveto ' . $testo($sx) . "\n";
      $ps .= '195 ' . $y . ' moveto ' . $testo($dx) . "\n";
      $y -= 24;
    };
    $cella('Annualità', 'Triennio', TRUE);
    for ($a = $dal; $a <= $anno; $a++) {
      $cella((string) $a, $a . '–' . ($a + 2));
    }
    $ps .= "showpage\n";

    $fs = \Drupal::service('file_system');
    $in = $fs->tempnam('temporary://', 'mprog');
    $out = $fs->tempnam('temporary://', 'mprog');
    try {
      file_put_contents($in, $ps);
      $cmd = escapeshellarg($gs) . ' -q -dSAFER -dNOPAUSE -dBATCH -sDEVICE=pdfwrite -sOutputFile=' . escapeshellarg($fs->realpath($out)) . ' -- ' . escapeshellarg($fs->realpath($in)) . ' 2>&1';
      exec($cmd, $output, $codice);
      $dati = (string) @file_get_contents($out);
      if ($codice !== 0 || strlen($dati) < 500 || !str_starts_with($dati, '%PDF')) {
        throw new \RuntimeException('Generazione del PDF non riuscita: ' . implode(' ', $output));
      }
      return $dati;
    }
    finally {
      @unlink($in);
      @unlink($out);
    }
  }

}
