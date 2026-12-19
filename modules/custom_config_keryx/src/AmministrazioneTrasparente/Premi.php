<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Performance: premi collegati alla performance (D.Lgs. 33/2013, art. 20).
 *
 * - c. 1 (obbligo keryx 9471): ammontare complessivo dei premi stanziati e
 *   ammontare dei premi effettivamente distribuiti;
 * - c. 2 (obbligo 9472): criteri per l'assegnazione del trattamento
 *   accessorio e distribuzione in forma aggregata, per dare conto della
 *   selettività.
 *
 * Nella scuola: Fondo dell'istituzione scolastica e altri compensi del MOF
 * (Miglioramento dell'offerta formativa), al lordo dipendente. I dati per
 * anno scolastico (risorse previste, distribuite a docenti e ATA) sono nelle
 * impostazioni di keryx: li compila PremiPdf leggendo i PDF al salvataggio dei
 * documenti, e si correggono a mano; i documenti (determinazione del MOF, prospetti) sono
 * documenti con obbligo 9471. I criteri sono nel contratto integrativo
 * (obbligo 9464): per non duplicare si rimanda a quella pagina (art. 9, c. 1).
 * I premi dei dirigenti scolastici sono pubblicati dall'Ufficio scolastico
 * regionale: collegamento configurabile.
 */
class Premi {

  /**
   * Obblighi keryx.
   */
  const AMMONTARE = 9471;
  const DATI = 9472;
  const CONTRATTI_INTEGRATIVI = 9464;

  /**
   * Righe per anno scolastico, dalla più recente.
   *
   * @return array
   *   Ogni riga: anno, previste, docenti, ata, totale (o NULL), nota.
   */
  public static function righe(): array {
    $righe = [];
    foreach (\Drupal::config('custom_config_keryx.settings')->get('premi_art20') ?? [] as $r) {
      $docenti = isset($r['docenti']) && $r['docenti'] !== '' && $r['docenti'] !== NULL ? (float) $r['docenti'] : NULL;
      $ata = isset($r['ata']) && $r['ata'] !== '' && $r['ata'] !== NULL ? (float) $r['ata'] : NULL;
      $righe[] = [
        'anno' => (string) $r['anno'],
        'previste' => isset($r['previste']) && $r['previste'] !== '' && $r['previste'] !== NULL ? (float) $r['previste'] : NULL,
        'docenti' => $docenti,
        'ata' => $ata,
        'totale' => $docenti !== NULL && $ata !== NULL ? round($docenti + $ata, 2) : NULL,
        'nota' => trim((string) ($r['nota'] ?? '')),
      ];
    }
    usort($righe, fn($a, $b) => strcmp($b['anno'], $a['anno']));
    return $righe;
  }

  /**
   * Importo in euro, formato italiano.
   */
  public static function euro(?float $v): string {
    return $v === NULL ? '' : '€ ' . number_format($v, 2, ',', '.');
  }

  /**
   * Percentuale con due decimali.
   */
  protected static function percentuale(?float $parte, ?float $totale): string {
    return ($parte === NULL || !$totale) ? '' : number_format($parte / $totale * 100, 2, ',', '.') . '%';
  }

  /**
   * Metadati di cache comuni.
   */
  protected static function cache(): CacheableMetadata {
    return (new CacheableMetadata())->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'));
  }

  /**
   * Collegamenti per scaricare i dati.
   */
  protected static function scarica(): string {
    $csv = Url::fromRoute('custom_config_keryx.dati_premi', ['formato' => 'csv'])->toString();
    $json = Url::fromRoute('custom_config_keryx.dati_premi', ['formato' => 'json'])->toString();
    return '<p><a class="btn btn-outline-primary btn-sm me-2" href="' . Html::escape($csv) . '">↓ CSV</a><a class="btn btn-outline-primary btn-sm" href="' . Html::escape($json) . '">↓ JSON</a></p>';
  }

  /**
   * Contenitore a tutta larghezza con la griglia di Bootstrap Italia, come l'elenco
   * dei documenti di keryx che segue.
   */
  protected static function contenitore(string $html): string {
    return '<section class="section pt-5 pb-0 full-width custom-config-keryx-premi"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>';
  }

  /**
   * Collegamento ai dati sui premi dei dirigenti scolastici pubblicati dall'USR.
   *
   * Delibera ANAC 430/2016, all. 2, art. 20: "Per i DS fare link ai siti USR
   * 'Amministrazione trasparente'" (la retribuzione di risultato dei dirigenti
   * scolastici è definita dall'USR).
   */
  protected static function dirigenti(): string {
    $usr = trim((string) \Drupal::config('custom_config_keryx.settings')->get('premi_usr_url'));
    return $usr ? '<p>Dirigenti scolastici: dati sui premi pubblicati dall\'Ufficio scolastico regionale nella sua sezione <a href="' . Html::escape($usr) . '">Amministrazione trasparente, Performance</a> (delibera ANAC 430/2016, allegato 2).</p>' : '';
  }

  /**
   * Pagina 9471: risorse previste e premi effettivamente distribuiti.
   */
  public static function buildAmmontare(): array {
    $e = fn($s) => Html::escape((string) $s);
    $html = self::dirigenti();
    $righe = self::righe();
    if ($righe) {
      $corpo = '';
      foreach ($righe as $r) {
        $corpo .= '<tr><th scope="row">' . $e($r['anno']) . '</th><td>' . ($r['previste'] !== NULL ? self::euro($r['previste']) : 'Dato non ancora disponibile') . '</td><td>' . ($r['totale'] !== NULL ? self::euro($r['totale']) : 'Dato non ancora disponibile') . '</td><td>' . $e($r['nota']) . '</td></tr>';
      }
      $html .= '<p>Personale docente e ATA: risorse previste e premi effettivamente distribuiti per anno scolastico, al lordo dipendente (D.Lgs. 33/2013, art. 20, c. 1). I documenti sono elencati sotto.</p>'
        . '<div class="table-responsive"><table class="table table-striped"><caption>Ammontare complessivo dei premi stanziati e distribuiti</caption><thead><tr><th scope="col">Anno scolastico</th><th scope="col">Risorse previste</th><th scope="col">Premi effettivamente distribuiti</th><th scope="col">Note</th></tr></thead><tbody>' . $corpo . '</tbody></table></div>'
        . self::scarica();
    }
    $build = [];
    if ($html) {
      $build = ['#markup' => Markup::create(self::contenitore($html)), '#weight' => 100];
    }
    self::cache()->applyTo($build);
    return $build;
  }

  /**
   * Pagina 9472: criteri e distribuzione aggregata.
   */
  public static function buildDati(): array {
    $e = fn($s) => Html::escape((string) $s);
    $cache = self::cache();
    $contratti = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load(self::CONTRATTI_INTEGRATIVI);
    $html = '<h3 class="h5">Criteri di attribuzione del trattamento accessorio</h3>'
      . '<p>I criteri per l\'attribuzione dei compensi accessori al personale docente e ATA sono definiti dal contratto integrativo d\'istituto di ciascun anno scolastico'
      . ($contratti ? ', pubblicato in <a href="' . $e($contratti->toUrl()->toString()) . '">Personale, Contrattazione integrativa, Contratti integrativi</a>' : '')
      . ' (D.Lgs. 33/2013, artt. 9, c. 1, e 20, c. 2).</p>'
      . self::dirigenti();
    if ($contratti) {
      $cache->addCacheableDependency($contratti);
    }
    $righe = array_filter(self::righe(), fn($r) => $r['totale'] !== NULL);
    if ($righe) {
      $corpo = '';
      $tot = ['docenti' => 0, 'ata' => 0];
      foreach ($righe as $r) {
        $tot['docenti'] += $r['docenti'];
        $tot['ata'] += $r['ata'];
        $corpo .= '<tr><th scope="row">' . $e($r['anno']) . '</th><td>' . self::euro($r['docenti']) . '</td><td>' . self::euro($r['ata']) . '</td><td>' . self::euro($r['totale']) . '</td><td>' . self::percentuale($r['docenti'], $r['totale']) . '</td><td>' . self::percentuale($r['ata'], $r['totale']) . '</td></tr>';
      }
      $totale = $tot['docenti'] + $tot['ata'];
      $html .= '<h3 class="h5 mt-4">Distribuzione del trattamento accessorio in forma aggregata</h3>'
        . '<p>Premi effettivamente distribuiti al personale docente e ATA, al lordo dipendente. Le percentuali sono calcolate sugli importi distribuiti; la distribuzione non è una graduatoria individuale.</p>'
        . '<div class="table-responsive"><table class="table table-striped"><caption>Premi effettivamente distribuiti per anno scolastico</caption><thead><tr><th scope="col">Anno scolastico</th><th scope="col">Docenti</th><th scope="col">Personale ATA</th><th scope="col">Totale distribuito</th><th scope="col">% docenti</th><th scope="col">% ATA</th></tr></thead><tbody>' . $corpo . '</tbody>'
        . '<tfoot><tr><th scope="row">Totale</th><td>' . self::euro($tot['docenti']) . '</td><td>' . self::euro($tot['ata']) . '</td><td>' . self::euro($totale) . '</td><td>' . self::percentuale($tot['docenti'], $totale) . '</td><td>' . self::percentuale($tot['ata'], $totale) . '</td></tr></tfoot></table></div>'
        . self::scarica();
    }
    $build = ['#markup' => Markup::create(self::contenitore($html)), '#weight' => 100];
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Dati per l'esportazione.
   */
  public static function esporta(): array {
    return array_map(fn($r) => [
      'anno_scolastico' => $r['anno'],
      'risorse_previste' => $r['previste'],
      'distribuiti_docenti' => $r['docenti'],
      'distribuiti_ata' => $r['ata'],
      'distribuiti_totale' => $r['totale'],
      'percentuale_docenti' => $r['totale'] ? round($r['docenti'] / $r['totale'] * 100, 2) : NULL,
      'percentuale_ata' => $r['totale'] ? round($r['ata'] / $r['totale'] * 100, 2) : NULL,
      'note' => $r['nota'],
    ], self::righe());
  }

  /**
   * CSV (separatore punto e virgola, UTF-8 con BOM).
   */
  public static function csv(): string {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Anno scolastico', 'Risorse previste', 'Distribuiti docenti', 'Distribuiti ATA', 'Distribuiti totale', '% docenti', '% ATA', 'Note'], ';');
    $n = fn($v) => $v === NULL ? '' : number_format($v, 2, ',', '');
    foreach (self::esporta() as $r) {
      fputcsv($out, [$r['anno_scolastico'], $n($r['risorse_previste']), $n($r['distribuiti_docenti']), $n($r['distribuiti_ata']), $n($r['distribuiti_totale']), $n($r['percentuale_docenti']), $n($r['percentuale_ata']), $r['note']], ';');
    }
    rewind($out);
    return stream_get_contents($out);
  }

  /**
   * Metadati di cache per l'esportazione.
   */
  public static function cacheEsportazione(): CacheableMetadata {
    return self::cache();
  }

}
