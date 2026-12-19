<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Disposizioni generali > Atti generali > Atti amministrativi generali (art. 12, c. 1).
 *
 * D.Lgs. 33/2013, art. 12, c. 1: direttive, circolari, programmi, istruzioni e ogni
 * atto che dispone in generale sull'organizzazione, sulle funzioni, sugli obiettivi,
 * sui procedimenti. Elenco in formato aperto (CSV e XLSX, art. 7) dei documenti con
 * l'obbligo 9403, con i campi dello schema ANAC dell'art. 12 (delibera 495/2024,
 * all. 5, "Atti generali"): Tipo di atto, Denominazione, Data (GG/MM/AAAA), Link.
 * Lo schema è sperimentale e volontario (delibera 495/2024): si usa come tracciato.
 *
 * Riproduce l'automatismo del modulo at_atti_generali_csv dei siti PASW: l'elenco
 * si genera ogni volta dai documenti pubblicati, senza lavoro della segreteria.
 *
 * Tipo di atto: valori ammessi dallo schema per le pubbliche amministrazioni
 * (Direttiva, Circolare, Programma, Istruzione, Decreto, Determinazione, Nota,
 * Provvedimento, Altro), ricavati dal titolo; "Altro" per regolamenti, manuali,
 * piani, protocolli e atti di indirizzo ("ogni atto che dispone in generale").
 * Data: la data dell'atto, cioè la data del documento nel sito.
 */
class AttiGenerali {

  /**
   * Obbligo keryx "Atti amministrativi generali".
   */
  const OBBLIGO = 9403;

  /**
   * Tipo di atto dello schema ANAC, dalla prima parola chiave trovata nel titolo.
   */
  const TIPI = [
    'direttiv' => 'Direttiva',
    'circolar' => 'Circolare',
    'istruzion' => 'Istruzione',
    'decreto' => 'Decreto',
    'determin' => 'Determinazione',
    'programma annuale' => 'Programma',
    'provvediment' => 'Provvedimento',
    'atto di nomina' => 'Provvedimento',
    'nota ' => 'Nota',
  ];

  /**
   * Documenti pubblicati con l'obbligo, dal più recente.
   *
   * @return array
   *   ['righe' => [[tipo, denominazione, data, link], ...], 'cache' => CacheableMetadata]
   */
  public static function dati(): array {
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:documento']);
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO)
      ->sort('created', 'DESC')
      ->execute();
    $righe = [];
    foreach ($storage->loadMultiple($ids) as $nodo) {
      /** @var \Drupal\node\NodeInterface $nodo */
      $righe[] = [
        self::tipo($nodo->label()),
        $nodo->label(),
        \Drupal::service('date.formatter')->format($nodo->getCreatedTime(), 'custom', 'd/m/Y'),
        $nodo->toUrl('canonical', ['absolute' => TRUE])->toString(),
      ];
      $cache->addCacheableDependency($nodo);
    }
    return ['righe' => $righe, 'cache' => $cache];
  }

  /**
   * Tipo di atto dello schema ANAC per un titolo.
   */
  public static function tipo(string $titolo): string {
    $t = preg_replace('/\s+/u', ' ', mb_strtolower($titolo)) . ' ';
    foreach (self::TIPI as $chiave => $tipo) {
      if (str_contains($t, $chiave)) {
        return $tipo;
      }
    }
    return 'Altro';
  }

  /**
   * Intestazione delle colonne (schema ANAC art. 12).
   */
  public static function intestazione(): array {
    return ['Tipo di atto', 'Denominazione', 'Data', 'Link'];
  }

  /**
   * CSV (UTF-8 con BOM, separatore punto e virgola, come i fogli di calcolo italiani).
   */
  public static function csv(array $righe): string {
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\xEF\xBB\xBF");
    fputcsv($h, self::intestazione(), ';', '"', '');
    foreach ($righe as $riga) {
      fputcsv($h, $riga, ';', '"', '');
    }
    rewind($h);
    $csv = stream_get_contents($h);
    fclose($h);
    return $csv;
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
    $foglio->setTitle('Atti generali art. 12');
    $foglio->fromArray(self::intestazione(), NULL, 'A1');
    $foglio->getStyle('A1:D1')->getFont()->setBold(TRUE);
    $n = 2;
    foreach ($righe as $riga) {
      $foglio->setCellValueExplicit('A' . $n, $riga[0], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
      $foglio->setCellValueExplicit('B' . $n, $riga[1], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
      $foglio->setCellValueExplicit('C' . $n, $riga[2], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
      $foglio->setCellValueExplicit('D' . $n, $riga[3], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
      $foglio->getCell('D' . $n)->getHyperlink()->setUrl($riga[3]);
      $n++;
    }
    foreach (['A' => 16, 'B' => 90, 'C' => 12, 'D' => 70] as $colonna => $larghezza) {
      $foglio->getColumnDimension($colonna)->setWidth($larghezza);
    }
    $foglio->setAutoFilter('A1:D' . max(1, $n - 1));
    $scrittore = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro);
    ob_start();
    $scrittore->save('php://output');
    return ob_get_clean();
  }

  /**
   * Riquadro con i collegamenti ai dati aperti, nella pagina dell'obbligo.
   */
  public static function build(): array {
    $collegamenti = [];
    $formati = ['csv' => 'CSV'];
    if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
      $formati['xlsx'] = 'XLSX';
    }
    foreach ($formati as $formato => $etichetta) {
      $collegamenti[] = [
        '#type' => 'link',
        '#title' => t('Scarica l\'elenco degli atti amministrativi generali (@formato)', ['@formato' => $etichetta]),
        '#url' => Url::fromRoute('custom_config_keryx.dati_art12', ['formato' => $formato]),
        '#attributes' => ['class' => ['btn', 'btn-outline-primary', 'btn-sm', 'me-2', 'mb-2'], 'download' => ''],
      ];
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-xxl', 'mt-5']],
      'testo' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => t('Elenco in formato aperto dei documenti di questa voce, con tipo di atto, denominazione, data e collegamento (D.Lgs. 33/2013, artt. 7 e 12, c. 1).'),
        '#attributes' => ['class' => ['mb-2']],
      ],
      'collegamenti' => $collegamenti,
      '#cache' => ['tags' => ['node_list:documento']],
    ];
  }

}
