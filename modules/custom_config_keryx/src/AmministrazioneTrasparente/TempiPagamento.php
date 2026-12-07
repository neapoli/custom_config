<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;

/**
 * Tempi di pagamento e debito scaduto dalla Piattaforma dei crediti commerciali (art. 33).
 *
 * D.Lgs. 33/2013, art. 33: indicatore annuale e trimestrale di tempestività dei pagamenti,
 * ammontare complessivo dei debiti e numero delle imprese creditrici, "anche attraverso il
 * ricorso a un portale unico". La Ragioneria generale dello Stato pubblica per singola
 * amministrazione i dati desunti dalla PCC (L. 145/2018, art. 1, c. 869): tempi medi
 * ponderati di pagamento e di ritardo delle fatture emesse nel periodo e debito commerciale
 * scaduto a fine trimestre. Il tempo medio ponderato di ritardo è calcolato come
 * l'indicatore di tempestività (D.P.C.M. 22/9/2014, art. 9).
 *
 * I dati sono nelle impostazioni di keryx (chiave pcc_dati), caricati dal kit di migrazione
 * (15-pagamenti/pcc_rgs.py, dal codice IPA della sede legale) con importa_pcc.php. Le pagine
 * li mostrano prima dei documenti della scuola (indicatori calcolati dalla segreteria).
 * Periodi mostrati: anno in corso e quattro precedenti (art. 8, c. 3).
 */
class TempiPagamento {

  /**
   * Obblighi keryx.
   */
  const ANNUALE = 9539;
  const TRIMESTRALE = 9540;
  const DEBITI = 9541;

  /**
   * Pagina RGS dei dati per singola amministrazione.
   */
  const FONTE = 'https://www.rgs.mef.gov.it/VERSIONE-I/tempi_di_pagamento_e_debiti_commerciali_delle_pubbliche_amministrazioni/monitoraggio/dati_per_singola_amministrazione/';

  /**
   * Periodi delle fatture (cumulati dal 1° gennaio).
   */
  const PERIODI = [
    'T1' => 'I trimestre',
    'S1' => 'I semestre',
    'M9' => 'primi nove mesi',
    'A' => 'anno',
  ];

  /**
   * Trimestri del debito scaduto.
   */
  const TRIMESTRI = ['T1' => 'I trimestre', 'T2' => 'II trimestre', 'T3' => 'III trimestre', 'T4' => 'IV trimestre'];

  /**
   * Obblighi gestiti.
   */
  public static function gestisce(int $obbligo): bool {
    return in_array($obbligo, [self::ANNUALE, self::TRIMESTRALE, self::DEBITI], TRUE);
  }

  /**
   * Righe di un tipo ("tempi" o "debito") nei cinque anni, dalla più recente.
   */
  public static function righe(string $tipo, ?array $periodi = NULL): array {
    $primo = (int) date('Y') - 4;
    $ordine = ['T1' => 1, 'S1' => 2, 'T2' => 2, 'M9' => 3, 'T3' => 3, 'A' => 4, 'T4' => 4];
    $righe = array_filter(\Drupal::config('custom_config_keryx.settings')->get('pcc_dati') ?? [],
      fn($r) => $r['tipo'] === $tipo && (int) $r['anno'] >= $primo && ($periodi === NULL || in_array($r['periodo'], $periodi, TRUE)));
    usort($righe, fn($a, $b) => [(int) $b['anno'], $ordine[$b['periodo']] ?? 0] <=> [(int) $a['anno'], $ordine[$a['periodo']] ?? 0]);
    return array_values($righe);
  }

  /**
   * Numero in formato italiano, o trattino.
   */
  protected static function cifra($v, int $decimali = 2, string $prefisso = ''): string {
    return ($v === NULL || $v === '') ? '–' : $prefisso . number_format((float) $v, $decimali, ',', '.');
  }

  /**
   * Data in formato italiano.
   */
  protected static function data(?string $iso): string {
    return $iso ? date('d/m/Y', strtotime($iso)) : '–';
  }

  /**
   * Collegamento al file RGS.
   */
  protected static function fonte(array $r): string {
    return empty($r['fonte']) ? '' : '<a href="' . Html::escape($r['fonte']) . '" title="File RGS (XLSX, nuova finestra)" target="_blank">XLSX</a>';
  }

  /**
   * Riquadro di una delle tre pagine.
   */
  public static function build(int $obbligo): array {
    $html = $obbligo === self::DEBITI ? self::debiti() : self::tempi($obbligo === self::ANNUALE ? ['A'] : ['T1', 'S1', 'M9']);
    $build = [];
    if ($html !== '') {
      $build = [
        '#markup' => Markup::create('<section class="section pt-5 pb-0 full-width custom-config-keryx-pcc"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
        '#weight' => 100,
      ];
    }
    (new CacheableMetadata())
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->setCacheMaxAge(86400)
      ->applyTo($build);
    return $build;
  }

  /**
   * Tabella dei tempi medi ponderati di pagamento e di ritardo.
   */
  protected static function tempi(array $periodi): string {
    $righe = self::righe('tempi', $periodi);
    if (!$righe) {
      return '';
    }
    $corpo = '';
    foreach ($righe as $r) {
      $periodo = 'Fatture emesse nel ' . self::PERIODI[$r['periodo']] . ' ' . $r['anno'];
      if ($r['periodo'] === 'A') {
        $periodo = 'Fatture emesse nell\'anno ' . $r['anno'];
      }
      elseif ($r['periodo'] === 'M9') {
        $periodo = 'Fatture emesse nei primi nove mesi del ' . $r['anno'];
      }
      $corpo .= '<tr><th scope="row">' . Html::escape($periodo) . '</th>';
      if (empty($r['presente'])) {
        $corpo .= '<td colspan="5">Istituto non presente nella pubblicazione RGS</td>';
      }
      else {
        $dovuto = $r['dovuto'] ?? $r['importo'] ?? NULL;
        $corpo .= '<td class="text-end">' . self::cifra($r['fatture'] ?? NULL, 0) . '</td>'
          . '<td class="text-end text-nowrap">' . self::cifra($dovuto, 2, '€ ') . '</td>'
          . '<td class="text-end text-nowrap">' . self::cifra($r['pagato'] ?? NULL, 2, '€ ') . '</td>'
          . '<td class="text-end">' . self::cifra($r['tmp'] ?? NULL) . '</td>'
          . '<td class="text-end fw-semibold">' . self::cifra($r['tmr'] ?? NULL) . '</td>';
      }
      $corpo .= '<td class="text-nowrap">' . self::data($r['pagamenti_al'] ?? NULL) . '</td><td>' . self::fonte($r) . '</td></tr>';
    }
    return '<h2 class="h4">Tempi di pagamento dalla Piattaforma dei crediti commerciali</h2>'
      . '<p>Dati pubblicati dalla Ragioneria generale dello Stato per singola amministrazione, desunti dalla Piattaforma dei crediti commerciali (PCC) (L. 145/2018, art. 1, c. 869). Il <strong>tempo medio ponderato di ritardo</strong> è calcolato come l\'indicatore di tempestività dei pagamenti (D.P.C.M. 22 settembre 2014, art. 9; D.Lgs. 33/2013, art. 33): giorni tra la scadenza e il pagamento di ogni fattura, pesati sugli importi; un valore negativo indica pagamenti in media prima della scadenza. I periodi sono cumulati dal 1° gennaio; i pagamenti sono quelli registrati fino alla data indicata. Fonte: <a href="' . Html::escape(self::FONTE) . '" target="_blank">RGS – Dati per singola amministrazione</a>.</p>'
      . '<div class="table-responsive"><table class="table table-sm"><caption>Tempi medi ponderati di pagamento e di ritardo (giorni)</caption><thead><tr>'
      . '<th scope="col">Periodo</th><th scope="col" class="text-end">Fatture</th><th scope="col" class="text-end">Importo dovuto</th><th scope="col" class="text-end">Importo pagato</th><th scope="col" class="text-end">Tempo medio di pagamento</th><th scope="col" class="text-end">Tempo medio di ritardo</th><th scope="col">Pagamenti al</th><th scope="col">Fonte</th>'
      . '</tr></thead><tbody>' . $corpo . '</tbody></table></div>';
  }

  /**
   * Tabella del debito commerciale scaduto a fine trimestre.
   */
  protected static function debiti(): string {
    $righe = self::righe('debito');
    if (!$righe) {
      return '';
    }
    $corpo = '';
    foreach ($righe as $r) {
      $corpo .= '<tr><th scope="row">' . Html::escape(self::TRIMESTRI[$r['periodo']] . ' ' . $r['anno']) . '</th><td class="text-nowrap">' . self::data($r['data'] ?? NULL) . '</td>';
      $corpo .= empty($r['presente'])
        ? '<td colspan="2">Istituto non presente nella pubblicazione RGS</td>'
        : '<td class="text-end text-nowrap">' . self::cifra($r['debito'] ?? NULL, 2, '€ ') . '</td><td>' . Html::escape($r['nota'] ?? '') . '</td>';
      $corpo .= '<td>' . self::fonte($r) . '</td></tr>';
    }
    return '<h2 class="h4">Debito commerciale scaduto dalla Piattaforma dei crediti commerciali</h2>'
      . '<p>Debito commerciale scaduto e non pagato alla fine di ciascun trimestre, pubblicato dalla Ragioneria generale dello Stato per singola amministrazione (L. 145/2018, art. 1, c. 869; D.Lgs. 33/2013, art. 33). La nota indica se l\'importo è stato comunicato dall\'Istituto o calcolato dalla Piattaforma. Il numero delle imprese creditrici non è nei dati della Ragioneria: è indicato nei documenti dell\'Istituto elencati sotto. Fonte: <a href="' . Html::escape(self::FONTE) . '" target="_blank">RGS – Dati per singola amministrazione</a>.</p>'
      . '<div class="table-responsive"><table class="table table-sm"><caption>Debito commerciale scaduto a fine trimestre</caption><thead><tr>'
      . '<th scope="col">Trimestre</th><th scope="col">Alla data</th><th scope="col" class="text-end">Debito scaduto</th><th scope="col">Nota</th><th scope="col">Fonte</th>'
      . '</tr></thead><tbody>' . $corpo . '</tbody></table></div>';
  }

}
