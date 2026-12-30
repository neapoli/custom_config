<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Bilanci, art. 29, c. 1-bis: lettura automatica del Modello A e del Modello H.
 *
 * Riproduce il modulo at_bilanci_aperti di PASW (e il lettore del kit di
 * migrazione, modelli_bilancio.py). Quando si salva un documento pubblicato
 * con l'obbligo 9522 "Bilancio preventivo" o 9524 "Bilancio consuntivo" (nuovo,
 * appena pubblicato o con allegati cambiati), il sito legge con Ghostscript il
 * PDF del Modello A (programma annuale, D.I. 129/2018, art. 5) o del Modello H
 * (conto finanziario, art. 23) e ne ricava, per aggregato (livello 1) e per
 * voce (livello 2), le entrate e le spese dell'esercizio. I dati vanno nelle
 * impostazioni (bilanci_dati) solo se per quell'esercizio e quel bilancio non
 * ci sono già: un esercizio inserito o corretto a mano non viene mai
 * sostituito. Prima di registrare si controlla che gli aggregati siano la
 * somma delle voci, che le colonne del Modello H rispettino d = b - c ed
 * e = a - b, che i totali corrispondano a quelli del modello e che nel
 * Modello A le entrate pareggino le spese: se un controllo non torna non si
 * registra nulla. L'esito è mostrato a chi salva e registrato nel log.
 */
class BilanciPdf {

  /**
   * Colonne del Modello H, nell'ordine delle lettere dell'intestazione.
   */
  const COLONNE_H = ['programmato', 'accertato', 'riscosso', 'residuo', 'differenza'];

  /**
   * Nomi propri e sigle che la maiuscola di frase porterebbe in minuscolo.
   */
  const PROPRI = [
    "banca d'italia" => "Banca d'Italia", "d'italia" => "d'Italia", 'unione europea' => 'Unione europea',
    'dallo stato' => 'dallo Stato', 'dello stato' => 'dello Stato', 'dalla regione' => 'dalla Regione',
    'l.440/97' => 'L. 440/97', '(fse)' => '(FSE)', '(fesr)' => '(FESR)', '(fsc)' => '(FSC)', 'n.a.c' => 'n.a.c.',
    ',viaggi' => ', viaggi', ',recuperi' => ', recuperi', ',tecnico' => ', tecnico', ' isp ' => ' ISP ',
  ];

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
    $tipo = in_array(Bilanci::PREVENTIVO, $obblighi, TRUE) ? 'preventivo' : (in_array(Bilanci::CONSUNTIVO, $obblighi, TRUE) ? 'consuntivo' : NULL);
    if ($tipo === NULL) {
      return;
    }
    $originale = $node->original ?? NULL;
    if ($originale instanceof NodeInterface && $originale->isPublished()
      && $originale->get('field_allegati')->getValue() === $node->get('field_allegati')->getValue()) {
      return;
    }
    $modello = $tipo === 'preventivo' ? 'A' : 'H';
    $messenger = \Drupal::messenger();
    $logger = \Drupal::logger('custom_config_keryx');
    $errori = [];
    $trovato = FALSE;
    foreach ($node->get('field_allegati')->referencedEntities() as $file) {
      if (!$file instanceof FileInterface || strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION)) !== 'pdf') {
        continue;
      }
      try {
        $testo = PremiPdf::testo($file);
      }
      catch (\Throwable $e) {
        continue;
      }
      if (self::modello($testo) !== $modello) {
        continue;
      }
      $trovato = TRUE;
      try {
        $letto = self::leggi($testo);
        $problemi = self::controlla($letto);
        if ($problemi) {
          throw new \RuntimeException(implode('; ', array_slice($problemi, 0, 3)) . (count($problemi) > 3 ? '; …' : ''));
        }
        $dati = self::dati($letto);
        if (self::registra($dati)) {
          $messenger->addStatus(t('Bilanci (art. 29): entrate e spese del @n @e lette dal Modello @m (@f). Le tabelle e i file CSV e JSON della pagina sono aggiornati.', ['@n' => $tipo === 'preventivo' ? 'programma annuale' : 'conto consuntivo', '@e' => $dati['esercizio'], '@m' => $modello, '@f' => $file->getFilename()]));
          $logger->notice('Bilanci art. 29: @t @e letto dal documento @nid (@f, @v voci).', ['@t' => $tipo, '@e' => $dati['esercizio'], '@nid' => $node->id(), '@f' => $file->getFilename(), '@v' => count($dati['voci'])]);
        }
        else {
          $messenger->addStatus(t('Bilanci (art. 29): i dati del @t @e sono già nelle impostazioni dell\'albo e restano invariati. Per sostituirli con quelli del PDF eliminare l\'esercizio nel riquadro dei bilanci e salvare di nuovo il documento.', ['@t' => $tipo, '@e' => $dati['esercizio']]));
        }
        return;
      }
      catch (\Throwable $e) {
        $errori[] = $file->getFilename() . ': ' . $e->getMessage();
      }
    }
    if ($trovato) {
      $motivo = implode('; ', $errori);
      $messenger->addWarning(t('Bilanci (art. 29): lettura automatica del Modello @m non riuscita (@r). Inserire gli importi nel riquadro dei bilanci delle impostazioni dell\'albo.', ['@m' => $modello, '@r' => $motivo]));
      $logger->warning('Bilanci art. 29, documento @nid: lettura del Modello @m non riuscita: @r', ['@nid' => $node->id(), '@m' => $modello, '@r' => $motivo]);
    }
  }

  /**
   * Modello del PDF: "A", "H" o NULL (altri documenti, compreso il Modello H bis).
   */
  public static function modello(string $testo): ?string {
    $t = preg_replace('/\s+/u', ' ', $testo);
    if (!preg_match('/Esercizio finanziario \d{4}/u', $t)) {
      return NULL;
    }
    if (preg_match('/MODELLO H\b(?![ -]?bis)/iu', $t) && !preg_match('/PER DESTINAZIONE|MODELLO H[ -]?bis/iu', $t)) {
      return 'H';
    }
    if (preg_match('/\bPROGRAMMA ANNUALE\b/u', $t) && preg_match('/\bMod\.? ?A\b/u', $t)) {
      return 'A';
    }
    return NULL;
  }

  /**
   * Importo "1.234,56" in euro.
   */
  protected static function importo(string $s): float {
    return round((float) str_replace(['.', ','], ['', '.'], $s), 2);
  }

  /**
   * Legge il testo di un Modello A o H (Ghostscript txtwrite).
   *
   * @return array
   *   modello, esercizio, entrate, spese, totali; ogni voce: livello, codice,
   *   descrizione e importi (Modello A: programmato; Modello H: COLONNE_H).
   */
  public static function leggi(string $testo): array {
    $modello = self::modello($testo);
    if ($modello === NULL) {
      throw new \RuntimeException('non è un Modello A o H');
    }
    preg_match('/Esercizio finanziario\s+(\d{4})/u', $testo, $m);
    $out = ['modello' => $modello, 'esercizio' => (int) $m[1], 'entrate' => [], 'spese' => [], 'totali' => []];
    // Con il segno: nel Modello H la differenza e=a-b può essere negativa.
    $num = '/(?<![\d.,])(?:(?<=\s)-)?\d{1,3}(?:\.\d{3})*,\d{2}(?![\d,])/u';
    $sezione = NULL;
    $soglia = NULL;
    $fineColonne = NULL;
    $ultima = NULL;
    foreach (preg_split('/\R/u', $testo) as $riga) {
      $riga = rtrim(str_replace("\t", ' ', $riga));
      // Colonna dell'intestazione "Livello 2" / "Liv. 2": i codici che iniziano prima sono aggregati.
      if (preg_match('/Liv(?:ello|\.)\s*2\b/u', $riga, $l, PREG_OFFSET_CAPTURE)) {
        $soglia = strlen(substr($riga, 0, $l[0][1]));
      }
      if (preg_match('/^\s*(?:Liv\. 1\s+Liv\. 2\s+)?(ENTRATE|SPESE)\b/u', $riga, $s)) {
        $sezione = strtolower($s[1]);
      }
      if (isset($l[0]) || isset($s[1])) {
        $l = $s = [];
        $ultima = NULL;
        continue;
      }
      if ($modello === 'H' && preg_match('/\ba\s+b\s+c\s+d=b-c\s+e=a-b\b/u', $riga)) {
        preg_match_all('/\b(?:a|b|c|d=b-c|e=a-b)\b/u', $riga, $c, PREG_OFFSET_CAPTURE);
        $fineColonne = array_map(fn($x) => $x[1] + strlen($x[0]), $c[0]);
        continue;
      }
      if (preg_match('/^\s*Totale (entrate|spese)\b/u', $riga, $t) && $sezione) {
        preg_match_all($num, $riga, $n);
        $out['totali'][$t[1]] = array_map([self::class, 'importo'], $n[0]);
        $ultima = NULL;
        continue;
      }
      if ($sezione === NULL || $soglia === NULL || preg_match('/Totale|Pag\. \d|Predisposto|Proposto|Approvato|DIRIGENTE|PRESIDENTE|Programmaz|Livello|Liv\. /u', $riga)) {
        $ultima = NULL;
        continue;
      }
      if (!preg_match('/^(\s*)(\d{2}|[A-Z]\d{0,3})\s+(\S.*)$/u', $riga, $r)) {
        // Descrizione su più righe: testo senza importi allineato alla descrizione.
        if ($ultima !== NULL && preg_match('/^(\s+)(\S.*)$/u', $riga, $c) && !preg_match($num, $riga)
          && abs(strlen($c[1]) - $ultima['_colonna']) <= 3) {
          $ultima['descrizione'] .= ' ' . trim($c[2]);
          $out[$sezione][$ultima['_indice']]['descrizione'] = $ultima['descrizione'];
        }
        continue;
      }
      $rientro = strlen($r[1]);
      $codice = $r[2];
      $resto = $r[3];
      $livello = $rientro < $soglia ? 1 : 2;
      // Codici validi: entrate 2 cifre; spese una lettera (aggregato) o lettera e cifre (voce).
      if ($sezione === 'entrate' ? !preg_match('/^\d{2}$/', $codice) : !preg_match($livello === 1 ? '/^[A-Z]$/' : '/^[A-Z]\d{2,3}$/', $codice)) {
        $ultima = NULL;
        continue;
      }
      // Riga Z del Modello A: la voce sulla stessa riga dell'aggregato.
      $voceSullaRiga = NULL;
      if ($livello === 1 && preg_match('/^([A-Z]\d{2,3})\s+(\S.*)$/u', $resto, $z)) {
        $voceSullaRiga = $z[1];
        $resto = $z[2];
      }
      // Aggregato ripetuto in testa alla pagina successiva.
      if ($livello === 1 && $voceSullaRiga === NULL) {
        foreach ($out[$sezione] as $v) {
          if ($v['livello'] === 1 && $v['codice'] === $codice) {
            $ultima = NULL;
            continue 2;
          }
        }
      }
      preg_match_all($num, $resto, $n, PREG_OFFSET_CAPTURE);
      $descrizione = trim($n[0] ? substr($resto, 0, $n[0][0][1]) : $resto);
      $importi = [];
      if ($modello === 'A') {
        $importi['programmato'] = $n[0] ? self::importo(end($n[0])[0]) : NULL;
      }
      else {
        if ($fineColonne === NULL) {
          throw new \RuntimeException('intestazione delle colonne del Modello H non trovata');
        }
        $importi = array_fill_keys(self::COLONNE_H, NULL);
        $base = strlen($riga) - strlen($resto);
        $fini = array_map(fn($x) => $base + $x[1] + strlen($x[0]), $n[0]);
        if (count($fini) > count($fineColonne)) {
          throw new \RuntimeException("troppi importi nella riga $codice");
        }
        $scelta = self::colonne($fineColonne, $fini);
        foreach ($scelta as $k => $colonna) {
          $importi[self::COLONNE_H[$colonna]] = self::importo($n[0][$k][0]);
        }
      }
      $descrCol = strlen($riga) - strlen($resto);
      if ($voceSullaRiga !== NULL) {
        $out[$sezione][] = ['livello' => 1, 'codice' => $codice, 'descrizione' => $descrizione] + $importi;
        $codice = $voceSullaRiga;
        $livello = 2;
      }
      $out[$sezione][] = ['livello' => $livello, 'codice' => $codice, 'descrizione' => $descrizione] + $importi;
      $ultima = ['descrizione' => $descrizione, '_colonna' => $descrCol, '_indice' => count($out[$sezione]) - 1];
    }
    if (!$out['entrate'] || !$out['spese']) {
      throw new \RuntimeException('entrate o spese non trovate');
    }
    return $out;
  }

  /**
   * Colonne (in ordine crescente) più vicine alla fine di ogni importo.
   */
  protected static function colonne(array $fineColonne, array $fini): array {
    $migliore = NULL;
    $costo = PHP_INT_MAX;
    $n = count($fini);
    $scegli = function (int $da, array $presi) use (&$scegli, &$migliore, &$costo, $fineColonne, $fini, $n) {
      if (count($presi) === $n) {
        $c = 0;
        foreach ($presi as $k => $col) {
          $c += abs($fineColonne[$col] - $fini[$k]);
        }
        if ($c < $costo) {
          $costo = $c;
          $migliore = $presi;
        }
        return;
      }
      for ($i = $da; $i < count($fineColonne); $i++) {
        $scegli($i + 1, array_merge($presi, [$i]));
      }
    };
    $scegli(0, []);
    return $migliore ?? [];
  }

  /**
   * Controlli: aggregati = somma delle voci, formule del Modello H, totali, pareggio.
   *
   * @return string[]
   *   Le differenze trovate (vuoto se tutto torna).
   */
  public static function controlla(array $m): array {
    $errori = [];
    $chiavi = $m['modello'] === 'A' ? ['programmato'] : self::COLONNE_H;
    $c = fn($v) => (int) round(($v ?? 0) * 100);
    foreach (['entrate', 'spese'] as $sez) {
      if ($m['modello'] === 'H') {
        foreach ($m[$sez] as $v) {
          [$a, $b, $cc, $d, $e] = array_map($c, [$v['programmato'], $v['accertato'], $v['riscosso'], $v['residuo'], $v['differenza']]);
          if ($b - $cc !== $d || $a - $b !== $e) {
            $errori[] = "$sez {$v['codice']}: colonne incoerenti";
          }
        }
      }
      $aggregato = NULL;
      $voci = [];
      foreach (array_merge($m[$sez], [['livello' => 1, 'codice' => NULL]]) as $v) {
        if ($v['livello'] === 1) {
          if ($aggregato && $voci) {
            foreach ($chiavi as $k) {
              $somma = array_sum(array_map(fn($x) => $c($x[$k] ?? NULL), $voci));
              if ($somma !== $c($aggregato[$k] ?? NULL)) {
                $errori[] = "$sez {$aggregato['codice']} $k: aggregato " . (($aggregato[$k] ?? 0)) . ' diverso dalla somma delle voci ' . ($somma / 100);
              }
            }
          }
          $aggregato = $v;
          $voci = [];
        }
        else {
          $voci[] = $v;
        }
      }
      // Totale del modello = somma degli aggregati (prima colonna; nel Modello A senza Z).
      $totale = $m['totali'][$sez][0] ?? NULL;
      if ($totale !== NULL) {
        $aggregati = array_filter($m[$sez], fn($v) => $v['livello'] === 1 && !($m['modello'] === 'A' && $v['codice'] === 'Z'));
        $somma = array_sum(array_map(fn($v) => $c($v['programmato']), $aggregati));
        if ($somma !== $c($totale)) {
          $errori[] = "totale $sez $totale diverso dalla somma degli aggregati " . ($somma / 100);
        }
      }
      else {
        $errori[] = "riga \"Totale $sez\" non trovata";
      }
    }
    if ($m['modello'] === 'A') {
      $tot = fn($sez) => array_sum(array_map(fn($v) => $c($v['programmato']), array_filter($m[$sez], fn($v) => $v['livello'] === 1)));
      if ($tot('entrate') !== $tot('spese')) {
        $errori[] = 'entrate e spese (compresa la disponibilità da programmare) non pareggiano';
      }
    }
    return $errori;
  }

  /**
   * Formato di bilanci_dati (come bilanci_config.py del kit).
   */
  public static function dati(array $m): array {
    $voci = [];
    foreach (['entrate', 'spese'] as $sez) {
      foreach ($m[$sez] as $v) {
        $voce = [
          'sezione' => $sez,
          'livello' => $v['livello'],
          'codice' => $v['codice'],
          'descrizione' => self::descrizione($v['descrizione']),
          'programmato' => $v['programmato'] ?? NULL,
          'accertato' => $v['accertato'] ?? NULL,
          'riscosso' => $v['riscosso'] ?? NULL,
          'residuo' => $v['residuo'] ?? NULL,
        ];
        if ($voce['livello'] === 2 && $voce['programmato'] === NULL && $voce['accertato'] === NULL && $voce['riscosso'] === NULL) {
          continue;
        }
        $voci[] = $voce;
      }
    }
    return [
      'esercizio' => $m['esercizio'],
      'tipo' => $m['modello'] === 'A' ? 'preventivo' : 'consuntivo',
      'modello' => $m['modello'],
      'voci' => $voci,
    ];
  }

  /**
   * Descrizione con la sola iniziale maiuscola, salvo nomi propri e sigle.
   */
  public static function descrizione(string $s): string {
    $t = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', trim($s))) . ' ';
    foreach (self::PROPRI as $da => $a) {
      $t = str_replace($da, $a, $t);
    }
    $t = str_replace('n.a.c..', 'n.a.c.', trim($t));
    return mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
  }

  /**
   * Registra l'esercizio in bilanci_dati se manca.
   *
   * @return bool
   *   TRUE se registrato, FALSE se c'era già.
   */
  public static function registra(array $dati): bool {
    $config = \Drupal::configFactory()->getEditable('custom_config_keryx.settings');
    $tutti = $config->get('bilanci_dati') ?? [];
    foreach ($tutti as $d) {
      if ((int) $d['esercizio'] === (int) $dati['esercizio'] && $d['tipo'] === $dati['tipo']) {
        return FALSE;
      }
    }
    $tutti[] = $dati;
    usort($tutti, fn($a, $b) => [$b['esercizio'], $a['tipo']] <=> [$a['esercizio'], $b['tipo']]);
    $config->set('bilanci_dati', $tutti)->save();
    return TRUE;
  }

}
