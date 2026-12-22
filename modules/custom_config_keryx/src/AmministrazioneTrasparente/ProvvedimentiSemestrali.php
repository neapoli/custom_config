<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Provvedimenti dirigenti amministrativi: elenchi semestrali (D.Lgs. 33/2013, art. 23, c. 1).
 *
 * L'art. 23, c. 1, chiede di pubblicare e aggiornare ogni sei mesi gli elenchi dei
 * provvedimenti dei dirigenti relativi alla scelta del contraente (lett. b) e agli
 * accordi con privati o altre amministrazioni (lett. d); la scheda sintetica del c. 2
 * e le lett. a e c sono state abrogate dal D.Lgs. 97/2016 (delibera ANAC 1310/2016,
 * § 5.5).
 *
 * L'elenco della lett. b si compone da solo dai provvedimenti pubblicati in Bandi di
 * gara e contratti (tipologie in self::TIPOLOGIE): data e numero di protocollo, oggetto, CIG con il
 * collegamento ai dati ANAC, affidatario e importo (letti dal PDF al salvataggio da
 * DeterminaPdf, correggibili a mano nel documento). Filtri per anno e semestre,
 * esportazione CSV, XLSX e JSON. Riproduce il modulo PASW at_provvedimenti_semestrali.
 * Gli accordi (lett. d) restano i documenti collegati alla voce, elencati da keryx.
 */
final class ProvvedimentiSemestrali {

  /**
   * Obbligo "Provvedimenti dirigenti amministrativi".
   */
  const OBBLIGO = 9485;

  /**
   * Dettaglio del CIG nei dati aperti ANAC.
   */
  const ANAC = 'https://dati.anticorruzione.it/superset/dashboard/dettaglio_cig/?cig=';

  /**
   * Righe per pagina in ogni semestre.
   */
  const PER_PAGINA = 20;

  /**
   * Tipologie dei provvedimenti della scelta del contraente (lett. b).
   *
   * Determine e decisioni a contrarre, bandi, avvisi, aggiudicazioni e nomine delle
   * commissioni giudicatrici pubblicati in Bandi di gara e contratti. Non i contratti
   * (non sono provvedimenti: c'è la loro determina) né gli avvisi di selezione del
   * personale (albo).
   */
  const TIPOLOGIE = ['Determine negoziali', 'Bandi e gare', 'Commissioni giudicatrici'];

  /**
   * Determine negoziali pubblicate, dalla più recente.
   *
   * @return array
   *   Righe con anno, semestre, data, numero, titolo, url, protocollo, cig,
   *   affidatario, importo, regime, annullato.
   */
  public static function righe(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $tipologie = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['name' => self::TIPOLOGIE, 'vid' => 'tipologia_documenti']);
    if (!$tipologie) {
      return [];
    }
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_tipologia_documento', array_keys($tipologie), 'IN')
      ->exists('field_data_inizio')
      ->exists('field_obbligo_di_pubblicazione')
      ->execute();
    $fuso = new \DateTimeZone(\Drupal::config('system.date')->get('timezone.default') ?: 'Europe/Rome');
    $righe = [];
    foreach (array_chunk($ids, 200) as $blocco) {
      foreach ($storage->loadMultiple($blocco) as $node) {
        $data = new \DateTime($node->get('field_data_inizio')->value, new \DateTimeZone('UTC'));
        $data->setTimezone($fuso);
        $importo = $node->hasField(DeterminaPdf::CAMPO_IMPORTO) ? $node->get(DeterminaPdf::CAMPO_IMPORTO)->value : NULL;
        $righe[] = [
          'nid' => (int) $node->id(),
          'anno' => (int) $data->format('Y'),
          'semestre' => (int) $data->format('n') <= 6 ? 1 : 2,
          'ordine' => $data->format('Y-m-d') . sprintf('%010d', $node->id()),
          'data' => $data->format('d/m/Y'),
          'numero' => $node->hasField('field_codice_identificativo') ? (string) $node->get('field_codice_identificativo')->value : '',
          'titolo' => $node->label(),
          'url' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(),
          'protocollo' => (string) $node->get('field_protocollo')->value,
          'cig' => strtoupper(trim((string) $node->get('field_cig')->value)),
          'affidatario' => $node->hasField(DeterminaPdf::CAMPO_AFFIDATARIO) ? (string) $node->get(DeterminaPdf::CAMPO_AFFIDATARIO)->value : '',
          'importo' => $importo !== NULL && $importo !== '' ? (float) $importo : NULL,
          'regime' => $node->hasField(DeterminaPdf::CAMPO_REGIME) ? (string) $node->get(DeterminaPdf::CAMPO_REGIME)->value : '',
          'annullato' => str_starts_with($node->label(), '[ANNULLATO]'),
        ];
      }
    }
    usort($righe, fn($a, $b) => strcmp($b['ordine'], $a['ordine']));
    return $righe;
  }

  /**
   * Anno e semestre richiesti (parametri anno e semestre dell'indirizzo).
   */
  public static function scelta(array $righe): array {
    $anni = array_values(array_unique(array_column($righe, 'anno')));
    rsort($anni);
    $richiesta = \Drupal::request()->query;
    $anno = (string) $richiesta->get('anno', '');
    if ($anno !== 'tutti') {
      $anno = in_array((int) $anno, $anni, TRUE) ? (int) $anno : (in_array((int) date('Y'), $anni, TRUE) ? (int) date('Y') : ($anni[0] ?? (int) date('Y')));
    }
    $semestre = (string) $richiesta->get('semestre', 'tutti');
    $semestre = in_array($semestre, ['1', '2'], TRUE) ? (int) $semestre : 'tutti';
    return [$anni, $anno, $semestre];
  }

  /**
   * Righe dell'anno e del semestre scelti.
   */
  public static function filtra(array $righe, $anno, $semestre): array {
    return array_values(array_filter($righe, fn($r) => ($anno === 'tutti' || $r['anno'] === $anno) && ($semestre === 'tutti' || $r['semestre'] === $semestre)));
  }

  /**
   * Importo in euro, con il regime.
   */
  public static function importo(array $r): string {
    if ($r['importo'] === NULL) {
      return '';
    }
    return '€ ' . number_format($r['importo'], 2, ',', '.') . ($r['regime'] !== '' ? ' (' . $r['regime'] . ')' : '');
  }

  /**
   * Intestazione dei dati aperti.
   */
  public static function intestazione(): array {
    return ['Anno', 'Semestre', 'Data', 'Numero', 'Provvedimento', 'Protocollo', 'CIG', 'Affidatario', 'Importo', 'Regime dell\'importo', 'Annullato', 'Link'];
  }

  /**
   * Riga dei dati aperti.
   */
  public static function valori(array $r): array {
    return [$r['anno'], $r['semestre'] . '° semestre', $r['data'], $r['numero'], $r['titolo'], $r['protocollo'], $r['cig'], $r['affidatario'], $r['importo'] === NULL ? '' : number_format($r['importo'], 2, '.', ''), $r['regime'], $r['annullato'] ? 'sì' : 'no', $r['url']];
  }

  /**
   * CSV (UTF-8 con BOM, punto e virgola).
   */
  public static function csv(array $righe): string {
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\xEF\xBB\xBF");
    fputcsv($h, self::intestazione(), ';', '"', '');
    foreach ($righe as $r) {
      fputcsv($h, self::valori($r), ';', '"', '');
    }
    rewind($h);
    $csv = stream_get_contents($h);
    fclose($h);
    return $csv;
  }

  /**
   * JSON.
   */
  public static function json(array $righe): string {
    $chiavi = ['anno', 'semestre', 'data', 'numero', 'provvedimento', 'protocollo', 'cig', 'affidatario', 'importo', 'regime_importo', 'annullato', 'link'];
    $dati = [];
    foreach ($righe as $r) {
      $v = self::valori($r);
      $v[1] = $r['semestre'];
      $v[8] = $r['importo'];
      $v[10] = $r['annullato'];
      $dati[] = array_combine($chiavi, $v);
    }
    return Json::encode([
      'titolo' => 'Provvedimenti dei dirigenti amministrativi (D.Lgs. 33/2013, art. 23, c. 1, lett. b)',
      'aggiornamento' => date('c'),
      'provvedimenti' => $dati,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  /**
   * XLSX, se PhpSpreadsheet è installato; NULL altrimenti.
   */
  public static function xlsx(array $righe): ?string {
    if (!class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
      return NULL;
    }
    $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $foglio = $libro->getActiveSheet();
    $foglio->setTitle('Provvedimenti art. 23');
    $foglio->fromArray(self::intestazione(), NULL, 'A1');
    $foglio->getStyle('A1:L1')->getFont()->setBold(TRUE);
    $n = 2;
    foreach ($righe as $r) {
      foreach (self::valori($r) as $i => $valore) {
        $colonna = chr(65 + $i);
        if ($i === 8 && $r['importo'] !== NULL) {
          $foglio->setCellValue($colonna . $n, $r['importo']);
          $foglio->getStyle($colonna . $n)->getNumberFormat()->setFormatCode('#,##0.00');
        }
        else {
          $foglio->setCellValueExplicit($colonna . $n, (string) $valore, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
      }
      $foglio->getCell('L' . $n)->getHyperlink()->setUrl($r['url']);
      $n++;
    }
    foreach (['A' => 7, 'B' => 12, 'C' => 11, 'D' => 12, 'E' => 70, 'F' => 14, 'G' => 13, 'H' => 35, 'I' => 12, 'J' => 20, 'K' => 10, 'L' => 60] as $colonna => $larghezza) {
      $foglio->getColumnDimension($colonna)->setWidth($larghezza);
    }
    $foglio->setAutoFilter('A1:L' . max(1, $n - 1));
    $scrittore = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro);
    ob_start();
    $scrittore->save('php://output');
    return ob_get_clean();
  }

  /**
   * Elenco nella pagina della voce: filtri, collegamenti ai dati aperti, tabella.
   */
  public static function build(): array {
    $righe = self::righe();
    [$anni, $anno, $semestre] = self::scelta($righe);
    $e = fn($s) => Html::escape((string) $s);

    $opzioniAnno = '';
    foreach ($anni as $a) {
      $opzioniAnno .= '<option value="' . $a . '"' . ($a === $anno ? ' selected' : '') . '>' . $a . '</option>';
    }
    $opzioniAnno .= '<option value="tutti"' . ($anno === 'tutti' ? ' selected' : '') . '>Tutti</option>';
    $opzioniSemestre = '';
    foreach (['tutti' => 'Tutti', 1 => '1° semestre (gennaio-giugno)', 2 => '2° semestre (luglio-dicembre)'] as $v => $l) {
      $opzioniSemestre .= '<option value="' . $v . '"' . ((string) $v === (string) $semestre ? ' selected' : '') . '>' . $l . '</option>';
    }
    // Accordi con soggetti privati o con altre amministrazioni (lett. d): documenti
    // collegati alla voce. Se non ce ne sono lo si dice, invece di rinviare a un
    // elenco che non c'è (FAQ ANAC 16.3: accordi, protocolli d'intesa, convenzioni).
    $numeroAccordi = (int) \Drupal::entityTypeManager()->getStorage('node')->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO)
      ->count()
      ->execute();
    $accordi = $numeroAccordi
      ? 'Gli accordi con soggetti privati o con altre amministrazioni (lett. d) sono i documenti elencati in fondo alla pagina.'
      : 'Gli accordi con soggetti privati o con altre amministrazioni (lett. d: accordi, protocolli d\'intesa, convenzioni, accordi di rete) si pubblicano come documenti di questa voce: al momento non ne sono pubblicati.';
    $html = '<p>Elenco dei provvedimenti del Dirigente scolastico per la scelta del contraente (D.Lgs. 33/2013, art. 23, c. 1, lett. b), aggiornato automaticamente dalle determine, dai bandi e avvisi, dalle aggiudicazioni e dalle nomine delle commissioni pubblicati in Bandi di gara e contratti. ' . $accordi . '</p>';
    $html .= '<form method="get" class="d-flex flex-wrap align-items-end gap-3 mb-3">'
      . '<div><label for="art23-anno" class="form-label">Anno</label><select id="art23-anno" name="anno" class="form-select">' . $opzioniAnno . '</select></div>'
      . '<div><label for="art23-semestre" class="form-label">Semestre</label><select id="art23-semestre" name="semestre" class="form-select">' . $opzioniSemestre . '</select></div>'
      . '<div><button type="submit" class="btn btn-primary">Mostra</button></div></form>';

    $query = ['anno' => $anno, 'semestre' => $semestre];
    $formati = ['csv' => 'CSV', 'json' => 'JSON'];
    if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
      $formati = ['csv' => 'CSV', 'xlsx' => 'XLSX', 'json' => 'JSON'];
    }
    $collegamenti = '';
    foreach ($formati as $formato => $etichetta) {
      $url = Url::fromRoute('custom_config_keryx.dati_art23', ['formato' => $formato], ['query' => $query])->toString();
      $collegamenti .= '<a class="btn btn-outline-primary btn-sm me-2 mb-2" href="' . $e($url) . '" download>Scarica l\'elenco (' . $etichetta . ')</a>';
    }
    $html .= '<p class="mb-3">' . $collegamenti . '</p>';

    $scelte = self::filtra($righe, $anno, $semestre);
    $gruppi = [];
    foreach ($scelte as $r) {
      $gruppi[$r['anno'] . '-' . $r['semestre']][] = $r;
    }
    if (!$gruppi) {
      $html .= '<p><em>Nessun provvedimento nel periodo scelto.</em></p>';
    }
    // Un riquadro richiudibile per semestre (aperto il più recente o quello di cui si
    // sfogliano le pagine) e un paginatore di PER_PAGINA righe per semestre.
    $pagine = (array) \Drupal::request()->query->all('pagina');
    $aperto = array_key_first($gruppi);
    foreach (array_keys($gruppi) as $chiave) {
      if (isset($pagine[$chiave])) {
        $aperto = $chiave;
      }
    }
    $html .= '<div class="accordion mt-3" id="art23-semestri">';
    foreach ($gruppi as $chiave => $voci) {
      [$a, $s] = explode('-', $chiave);
      $id = 'art23-' . $a . '-' . $s;
      $apri = $chiave === $aperto;
      $totale = count($voci);
      $numeroPagine = max(1, (int) ceil($totale / self::PER_PAGINA));
      $pagina = min($numeroPagine, max(1, (int) ($pagine[$chiave] ?? 1)));
      $voci = array_slice($voci, ($pagina - 1) * self::PER_PAGINA, self::PER_PAGINA);
      $html .= '<div class="accordion-item"><h3 class="accordion-header" id="' . $id . '-titolo">'
        . '<button class="accordion-button' . ($apri ? '' : ' collapsed') . '" type="button" data-bs-toggle="collapse" data-bs-target="#' . $id . '" aria-expanded="' . ($apri ? 'true' : 'false') . '" aria-controls="' . $id . '">'
        . $s . '° semestre ' . $a . ' – ' . $totale . ' provvedimenti</button></h3>'
        . '<div id="' . $id . '" class="accordion-collapse collapse' . ($apri ? ' show' : '') . '" role="region" aria-labelledby="' . $id . '-titolo"><div class="accordion-body">';
      $html .= '<div class="table-responsive"><table class="table table-sm table-striped"><caption class="visually-hidden">Provvedimenti del ' . $s . '° semestre ' . $a . '</caption><thead><tr><th scope="col">Data</th><th scope="col">Provvedimento</th><th scope="col">CIG</th><th scope="col">Affidatario</th><th scope="col">Importo</th></tr></thead><tbody>';
      foreach ($voci as $r) {
        $html .= '<tr><td>' . $e($r['data']) . '</td>'
          . '<td><a href="' . $e($r['url']) . '">' . $e($r['titolo']) . '</a>'
          . ($r['protocollo'] !== '' ? '<br><span class="small">Prot. ' . $e($r['protocollo']) . ($r['numero'] !== '' ? ' – n. ' . $e($r['numero']) : '') . '</span>' : '') . '</td>'
          . '<td>' . ($r['cig'] !== '' ? '<a href="' . $e(self::ANAC . rawurlencode($r['cig'])) . '">' . $e($r['cig']) . '</a>' : '') . '</td>'
          . '<td>' . $e($r['affidatario']) . '</td>'
          . '<td class="text-nowrap">' . $e(self::importo($r)) . '</td></tr>';
      }
      $html .= '</tbody></table></div>';
      if ($numeroPagine > 1) {
        $html .= '<nav class="pagination-wrapper justify-content-center" aria-label="Pagine del ' . $s . '° semestre ' . $a . '"><ul class="pagination">';
        for ($n = 1; $n <= $numeroPagine; $n++) {
          $url = Url::fromRoute('<current>', [], ['query' => ['anno' => $anno, 'semestre' => $semestre, 'pagina' => [$chiave => $n]], 'fragment' => $id . '-titolo'])->toString();
          $html .= $n === $pagina
            ? '<li class="page-item active"><a class="page-link" href="' . $e($url) . '" aria-current="page">' . $n . '</a></li>'
            : '<li class="page-item"><a class="page-link" href="' . $e($url) . '">' . $n . '</a></li>';
        }
        $html .= '</ul></nav>';
      }
      $html .= '</div></div></div>';
    }
    $html .= '</div>';
    return [
      '#markup' => Markup::create('<section class="section pt-4 pb-0 full-width custom-config-keryx-art23"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
      '#weight' => 100,
      '#cache' => [
        'tags' => ['node_list:documento'],
        'contexts' => ['url.query_args:anno', 'url.query_args:semestre', 'url.query_args:pagina', 'user.permissions'],
      ],
    ];
  }

}
