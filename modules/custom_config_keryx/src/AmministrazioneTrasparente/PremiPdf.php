<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Performance, art. 20, c. 1: lettura automatica degli importi dai PDF.
 *
 * Riproduce il modulo at_premi_performance di PASW (PremiPdfExtractor,
 * PremiDistribuzioneParser e la lettura degli atti di costituzione del MOF).
 * Quando si salva un documento pubblicato con l'obbligo 9471 "Ammontare
 * complessivo dei premi":
 * - "Determinazione/Costituzione ... MOF ...": risorse previste, dalla riga
 *   "TOTALE DISPONIBILITÀ CEDOLINO UNICO <anno>" (o "DOTAZIONE A.S. <anno>"),
 *   colonna lordo dipendente;
 * - "... premi (effettivamente) distribuiti ...": premi distribuiti a docenti e
 *   ATA, dalla tabella "Distribuzione per qualifica di personale" (o dalle voci
 *   liquidate del prospetto, con la quadratura impegnato = liquidato + residuo).
 *
 * Gli importi letti vanno nelle impostazioni (premi_art20) solo nei campi
 * vuoti: un valore inserito o corretto a mano non viene mai sostituito. Per
 * rileggere un PDF si svuota il campo nelle impostazioni e si salva di nuovo il
 * documento. L'esito è mostrato a chi salva e registrato nel log.
 */
class PremiPdf {

  /**
   * Chiamata da hook_node_insert() e hook_node_update().
   */
  public static function alSalvataggio(NodeInterface $node): void {
    if ($node->bundle() !== 'documento' || !$node->isPublished()
      || !$node->hasField('field_obbligo_di_pubblicazione') || !$node->hasField('field_allegati')
      || $node->get('field_allegati')->isEmpty()) {
      return;
    }
    $obblighi = array_map('intval', array_column($node->get('field_obbligo_di_pubblicazione')->getValue(), 'target_id'));
    if (!in_array(Premi::AMMONTARE, $obblighi, TRUE)) {
      return;
    }
    // Su un aggiornamento si rilegge solo se sono cambiati gli allegati o la
    // pubblicazione (come PASW).
    $originale = $node->original ?? NULL;
    if ($originale instanceof NodeInterface && $originale->isPublished()
      && $originale->get('field_allegati')->getValue() === $node->get('field_allegati')->getValue()) {
      return;
    }
    $titolo = $node->label();
    if (preg_match('/premi\s+(effettivamente\s+)?distribui?ti/iu', $titolo)) {
      $tipo = 'distribuiti';
    }
    elseif (preg_match('/\b(determinazione|costituzione)\b/iu', $titolo) && preg_match('/\bMOF\b/u', $titolo)) {
      $tipo = 'previste';
    }
    else {
      return;
    }

    $anno = self::anno($titolo);
    $esiti = [];
    $letti = NULL;
    foreach ($node->get('field_allegati')->referencedEntities() as $file) {
      if (!$file instanceof FileInterface || strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION)) !== 'pdf') {
        continue;
      }
      $annoFile = $anno ?? self::anno($file->getFilename());
      try {
        if ($annoFile === NULL) {
          throw new \RuntimeException('anno scolastico non riconosciuto nel titolo né nel nome del file');
        }
        $testo = self::testo($file);
        $letti = $tipo === 'previste'
          ? ['anno' => $annoFile, 'previste' => self::risorsePreviste($testo, $annoFile)]
          : ['anno' => $annoFile] + self::distribuiti($testo, $annoFile);
        break;
      }
      catch (\Throwable $e) {
        $esiti[] = $file->getFilename() . ': ' . $e->getMessage();
      }
    }

    $messenger = \Drupal::messenger();
    $logger = \Drupal::logger('custom_config_keryx');
    if ($letti === NULL) {
      $motivo = $esiti ? implode('; ', $esiti) : 'nessun PDF allegato';
      $messenger->addWarning(t('Premi (art. 20): lettura automatica del PDF non riuscita (@m). Inserire gli importi nel riquadro "Performance: premi (art. 20)" delle impostazioni dell\'albo.', ['@m' => $motivo]));
      $logger->warning('Premi art. 20, documento @nid: lettura non riuscita: @m', ['@nid' => $node->id(), '@m' => $motivo]);
      return;
    }
    [$scritti, $tenuti] = self::registra($letti, $node);
    $euro = fn($k) => Premi::euro($letti[$k]);
    $letto = $tipo === 'previste'
      ? 'risorse previste ' . $euro('previste')
      : 'distribuiti a docenti ' . $euro('docenti') . ', ad ATA ' . $euro('ata');
    if ($scritti) {
      $messenger->addStatus(t('Premi (art. 20), anno @a: letti dal PDF @l. La tabella della pagina è aggiornata.', ['@a' => $letti['anno'], '@l' => $letto]));
      $logger->notice('Premi art. 20, anno @a: importi letti dal documento @nid (@l).', ['@a' => $letti['anno'], '@nid' => $node->id(), '@l' => $letto]);
    }
    if ($tenuti) {
      $messenger->addWarning(t('Premi (art. 20), anno @a: dal PDF risultano @l, ma nelle impostazioni c\'è già un valore (@c), che resta invariato. Per usare quello del PDF svuotare il campo nel riquadro "Performance: premi (art. 20)" e salvare di nuovo il documento.', ['@a' => $letti['anno'], '@l' => $letto, '@c' => implode(', ', $tenuti)]));
    }
  }

  /**
   * Anno scolastico "AAAA/AAAA" da un titolo o da un nome di file.
   */
  public static function anno(string $s): ?string {
    if (!preg_match('/\b(20\d{2})\s*[\/-]\s*((?:20)?\d{2})\b/u', $s, $m)) {
      return NULL;
    }
    $inizio = (int) $m[1];
    $fine = (int) $m[2];
    if ($fine < 100) {
      $fine += intdiv($inizio, 100) * 100;
    }
    return $fine === $inizio + 1 ? $inizio . '/' . $fine : NULL;
  }

  /**
   * Testo del PDF con Ghostscript (come PASW).
   */
  public static function testo(FileInterface $file): string {
    $path = \Drupal::service('file_system')->realpath($file->getFileUri());
    if (!$path || !is_readable($path)) {
      throw new \RuntimeException('PDF non leggibile');
    }
    $processo = proc_open('gs -q -dSAFER -dNOPAUSE -dBATCH -sDEVICE=txtwrite -sOutputFile=- -- ' . escapeshellarg($path), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($processo)) {
      throw new \RuntimeException('Ghostscript non disponibile');
    }
    fclose($pipes[0]);
    $testo = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($processo) !== 0 || !is_string($testo) || trim($testo) === '') {
      throw new \RuntimeException('testo del PDF vuoto (scansione?)');
    }
    return $testo;
  }

  /**
   * Importi "1.234,56" della riga, in centesimi.
   */
  protected static function importi(string $riga): array {
    preg_match_all('/(?<![\d.,])(?:\d{1,3}(?:\.\d{3})+|\d+),\d{2}(?!\d)/u', $riga, $m);
    return array_map(function ($v) {
      [$intero, $decimali] = explode(',', str_replace('.', '', $v));
      return (int) $intero * 100 + (int) $decimali;
    }, $m[0]);
  }

  /**
   * Risorse previste dall'atto di costituzione del MOF, lordo dipendente.
   */
  public static function risorsePreviste(string $testo, string $anno): float {
    [$a, $b] = explode('/', $anno);
    $annoRe = $a . '\s*[\/-]\s*' . $b;
    $trovati = [];
    foreach (['/\bTOTALE\s+DISPONIBIL[I]?T[AÀ]\s+CEDOLINO\s+UNICO\s+' . $annoRe . '\b/iu', '/\bDOTAZIONE\s+A\.?\s*S\.?\s*' . $annoRe . '\b/iu'] as $schema) {
      foreach (preg_split('/\R/u', $testo) as $riga) {
        $riga = preg_replace('/\s+/u', ' ', trim($riga));
        if (!preg_match($schema, $riga)) {
          continue;
        }
        // Ghostscript a volte spezza le cifre ("9 5.264,61"): spazi ammessi
        // dentro il numero, come in PASW.
        preg_match_all('/(?<![\d.,])\d[\d\s.]*,\d{2}(?!\d)/u', preg_replace('/^.*?\b' . $annoRe . '\b/u', '', $riga, 1), $m);
        $valori = array_map(fn($v) => self::importi(preg_replace('/\s+/u', '', $v))[0], $m[0]);
        // Colonne: lordo Stato, lordo dipendente.
        if (count($valori) !== 2 || $valori[0] <= $valori[1] || $valori[1] <= 0) {
          throw new \RuntimeException('importi lordo Stato e lordo dipendente non validi nella riga "' . $riga . '"');
        }
        $trovati[] = $valori[1];
      }
      if ($trovati) {
        break;
      }
    }
    $trovati = array_values(array_unique($trovati));
    if (count($trovati) !== 1) {
      throw new \RuntimeException($trovati ? 'più totali diversi nel PDF' : 'riga "TOTALE DISPONIBILITÀ CEDOLINO UNICO ' . $anno . '" non trovata');
    }
    return $trovati[0] / 100;
  }

  /**
   * Premi distribuiti a docenti e ATA, in euro.
   *
   * @return array
   *   ['docenti' => float, 'ata' => float].
   */
  public static function distribuiti(string $testo, string $anno): array {
    if (!preg_match('/MOF\s+a\.\s*s\.\s*' . preg_quote($anno, '/') . '\b/iu', $testo)) {
      throw new \RuntimeException('l\'anno ' . $anno . ' non compare nel PDF ("MOF a.s. ' . $anno . '")');
    }
    $righe = array_map('trim', preg_split('/\R/u', $testo));
    if (preg_match('/^\s*Distribuzione per qualifica di personale\b/imu', $testo)) {
      [$docenti, $ata] = self::tabellaQualifiche($righe);
    }
    else {
      [$docenti, $ata] = self::vociLiquidate($righe, $testo);
    }
    return ['docenti' => $docenti / 100, 'ata' => $ata / 100];
  }

  /**
   * Tabella "Distribuzione per qualifica di personale": docenti, DSGA, sostituto
   * DSGA, assistenti amministrativi, collaboratori scolastici, totale.
   */
  protected static function tabellaQualifiche(array $righe): array {
    $inizio = NULL;
    foreach ($righe as $i => $riga) {
      if (preg_match('/^Distribuzione per qualifica di personale\b/iu', $riga)) {
        if ($inizio !== NULL) {
          throw new \RuntimeException('tabella delle qualifiche ripetuta');
        }
        $inizio = $i + 1;
      }
    }
    if ($inizio === NULL) {
      throw new \RuntimeException('tabella delle qualifiche non trovata');
    }
    $voci = ['/^Docenti\b/iu', '/^Direttore\s+DSGA\b/iu', '/^Sostituto\s+DSGA\b/iu', '/^Assistenti\s+Amministrativi\b/iu', '/^Collaboratori\s+scolastici\b/iu', '/^Totale\b/iu'];
    $righe = array_values(array_filter(array_slice($righe, $inizio), fn($r) => $r !== ''));
    if (count($righe) < count($voci)) {
      throw new \RuntimeException('tabella delle qualifiche incompleta');
    }
    $valori = [];
    foreach ($voci as $k => $voce) {
      if (!preg_match($voce, $righe[$k], $m)) {
        throw new \RuntimeException('qualifica mancante o fuori ordine: "' . $righe[$k] . '"');
      }
      $importo = preg_replace('/[\s\x{00A0}€]/u', '', substr($righe[$k], strlen($m[0])));
      if (!preg_match('/^(?:\d{1,3}(?:\.\d{3})+|\d+),\d{2}$/', $importo)) {
        throw new \RuntimeException('importo non riconoscibile: "' . $righe[$k] . '"');
      }
      $valori[] = self::importi($importo)[0];
    }
    $docenti = $valori[0];
    $ata = array_sum(array_slice($valori, 1, 4));
    if ($docenti <= 0 || $ata <= 0 || $docenti + $ata !== $valori[5]) {
      throw new \RuntimeException('docenti + ATA non corrisponde al totale della tabella');
    }
    return [$docenti, $ata];
  }

  /**
   * Prospetto con le colonne impegnato, liquidato, residuo: somma delle voci
   * liquidate, con la quadratura impegnato = liquidato + residuo su ogni riga.
   */
  protected static function vociLiquidate(array $righe, string $testo): array {
    $finalizzazioni = preg_match('/Totale\s+finalizzazioni\s+personale\s+docente/ui', $testo) && preg_match('/Totale\s+finalizzazioni\s+personale\s+ATA/ui', $testo);
    $liquidato = function (string $schema, int $attese = 1) use ($righe): array {
      $trovati = [];
      foreach ($righe as $riga) {
        if (!preg_match($schema, $riga)) {
          continue;
        }
        $v = self::importi($riga);
        if (count($v) !== 3) {
          // Righe riepilogative senza le tre colonne (es. economie).
          continue;
        }
        if ($v[0] !== $v[1] + $v[2]) {
          throw new \RuntimeException('impegnato diverso da liquidato + residuo: "' . $riga . '"');
        }
        $trovati[] = $v[1];
      }
      if (count($trovati) !== $attese) {
        throw new \RuntimeException('voce assente o ripetuta: ' . trim($schema, '/ui'));
      }
      return $trovati;
    };
    if ($finalizzazioni) {
      $docenti = $liquidato('/Totale\s+finalizzazioni\s+personale\s+docente/ui')[0]
        + $liquidato('/Funzioni\s+strumentali\s+a\.s\./ui')[0]
        + $liquidato('/Ore\s+eccedenti\s+sostituzione\s+colleghi/ui')[0];
      $ata = $liquidato('/Totale\s+finalizzazioni\s+personale\s+ATA/ui')[0]
        + $liquidato('/Incarichi\s+specifici\s+a\.s\./ui')[0];
    }
    else {
      $totali = $liquidato('/^Totale\s+/ui', 2);
      $docenti = $totali[0] + $liquidato('/Funzioni\s+strumentali/ui')[0] + $liquidato('/Ore\s+eccedenti\s+colleghi\s+assenti/ui')[0];
      $ata = $totali[1] + $liquidato('/Incarico\s+specifico\s+ATA/ui')[0];
    }
    if ($docenti <= 0 || $ata <= 0) {
      throw new \RuntimeException('importi liquidati non validi');
    }
    return [$docenti, $ata];
  }

  /**
   * Scrive gli importi letti nei soli campi vuoti dell'anno.
   *
   * @return array
   *   [campi scritti, campi già compilati lasciati invariati (descrizione)].
   */
  protected static function registra(array $letti, NodeInterface $node): array {
    $config = \Drupal::configFactory()->getEditable('custom_config_keryx.settings');
    $righe = $config->get('premi_art20') ?? [];
    $indice = NULL;
    foreach ($righe as $i => $r) {
      if (($r['anno'] ?? '') === $letti['anno']) {
        $indice = $i;
      }
    }
    if ($indice === NULL) {
      $righe[] = ['anno' => $letti['anno'], 'previste' => NULL, 'docenti' => NULL, 'ata' => NULL, 'nota' => ''];
      $indice = array_key_last($righe);
    }
    $scritti = [];
    $tenuti = [];
    foreach (['previste', 'docenti', 'ata'] as $campo) {
      if (!array_key_exists($campo, $letti)) {
        continue;
      }
      $attuale = $righe[$indice][$campo] ?? NULL;
      if ($attuale === NULL || $attuale === '') {
        $righe[$indice][$campo] = round($letti[$campo], 2);
        $scritti[] = $campo;
      }
      elseif (abs((float) $attuale - $letti[$campo]) >= 0.005) {
        $tenuti[] = $campo . ' ' . Premi::euro((float) $attuale);
      }
    }
    if ($scritti) {
      if (trim((string) ($righe[$indice]['nota'] ?? '')) === '') {
        $righe[$indice]['nota'] = 'Importi letti automaticamente dai documenti pubblicati (determinazione MOF e prospetto dei premi distribuiti).';
      }
      $config->set('premi_art20', array_values($righe))->save();
    }
    return [$scritti, $tenuti];
  }

}
