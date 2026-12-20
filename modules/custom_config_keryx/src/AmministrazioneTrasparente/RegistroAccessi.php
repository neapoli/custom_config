<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Altri contenuti > Accesso civico > Registro degli accessi (obbligo keryx 9567).
 *
 * Delibera ANAC 1309/2016, § 9: registro delle richieste di accesso (documentale, civico,
 * generalizzato) con oggetto, data della richiesta, esito e data della decisione, dati
 * personali oscurati, aggiornato almeno ogni sei mesi in "Altri contenuti - accesso civico".
 *
 * Riproduce la vista "registro_richieste_di_accesso" dei siti PASW (tabella ed esportazione
 * XLS): la tabella si genera dai documenti pubblicati con l'obbligo 9567, uno per richiesta,
 * il cui testo è un elenco puntato con le voci "Tipologia di accesso", "Data di
 * presentazione", "Protocollo dell'istanza", "Oggetto", "Presenza di controinteressati",
 * "Esito", "Data del provvedimento", "Tempo di risposta", "Sintesi della motivazione".
 * Esportazione CSV, XLSX e JSON.
 */
class RegistroAccessi {

  const OBBLIGO = 9567;

  /**
   * Colonne: chiave => [intestazione, etichetta nel testo del documento].
   */
  const COLONNE = [
    'data_richiesta' => ['Data della richiesta', 'Data di presentazione'],
    'protocollo' => ['Protocollo', "Protocollo dell'istanza"],
    'tipologia' => ['Tipologia di accesso', 'Tipologia di accesso'],
    'oggetto' => ['Oggetto', 'Oggetto'],
    'controinteressati' => ['Controinteressati', 'Presenza di controinteressati'],
    'esito' => ['Esito', 'Esito'],
    'data_decisione' => ['Data della decisione', 'Data del provvedimento'],
    'giorni' => ['Tempo di risposta (giorni)', 'Tempo di risposta'],
    'motivazione' => ['Sintesi della motivazione', 'Sintesi della motivazione'],
  ];

  /**
   * Richieste pubblicate, dalla più recente.
   */
  public static function righe(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO)
      ->execute();
    $righe = [];
    foreach ($storage->loadMultiple($ids) as $nodo) {
      $voci = [];
      if (preg_match_all('#<li[^>]*>(.*?)</li>#su', (string) $nodo->get('body')->value, $m)) {
        foreach ($m[1] as $li) {
          $testo = trim(html_entity_decode(strip_tags($li), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
          $testo = trim(str_replace("\xC2\xA0", ' ', $testo));
          if (str_contains($testo, ':')) {
            [$etichetta, $valore] = array_map('trim', explode(':', $testo, 2));
            $voci[mb_strtolower($etichetta)] = $valore;
          }
        }
      }
      $riga = [];
      foreach (self::COLONNE as $chiave => [, $etichetta]) {
        $riga[$chiave] = $voci[mb_strtolower($etichetta)] ?? '';
      }
      $riga['giorni'] = preg_replace('/\s*giorni?$/u', '', $riga['giorni']);
      // Senza data nel testo, la data del documento.
      if (!preg_match('#^\d\d/\d\d/\d{4}$#', $riga['data_richiesta'])) {
        $riga['data_richiesta'] = date('d/m/Y', $nodo->getCreatedTime());
      }
      $riga['titolo'] = $nodo->label();
      $riga['url'] = $nodo->toUrl('canonical', ['absolute' => TRUE])->toString();
      $righe[] = $riga;
    }
    $ordine = fn(string $d) => implode('', array_reverse(explode('/', $d)));
    usort($righe, fn($a, $b) => [$ordine($b['data_richiesta']), $b['protocollo']] <=> [$ordine($a['data_richiesta']), $a['protocollo']]);
    return $righe;
  }

  /**
   * Intestazione dell'esportazione.
   */
  protected static function intestazione(): array {
    return array_merge(array_column(self::COLONNE, 0), ['Link']);
  }

  /**
   * Righe piatte per l'esportazione.
   */
  public static function esporta(): array {
    return array_map(fn($r) => array_merge(array_intersect_key($r, self::COLONNE), ['link' => $r['url']]), self::righe());
  }

  /**
   * CSV (UTF-8 con BOM, punto e virgola).
   */
  public static function csv(): string {
    $h = fopen('php://temp', 'r+');
    fputcsv($h, self::intestazione(), ';', '"', '');
    foreach (self::esporta() as $r) {
      fputcsv($h, array_values($r), ';', '"', '');
    }
    rewind($h);
    return "\xEF\xBB\xBF" . stream_get_contents($h);
  }

  /**
   * XLSX, se PhpSpreadsheet è installato; NULL altrimenti.
   */
  public static function xlsx(): ?string {
    if (!class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
      return NULL;
    }
    $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $foglio = $libro->getActiveSheet();
    $foglio->setTitle('Registro degli accessi');
    $foglio->fromArray(self::intestazione(), NULL, 'A1');
    $foglio->getStyle('A1:J1')->getFont()->setBold(TRUE);
    $n = 2;
    foreach (self::esporta() as $r) {
      $c = 'A';
      foreach (array_values($r) as $valore) {
        $foglio->setCellValueExplicit($c . $n, (string) $valore, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $c++;
      }
      $foglio->getCell('J' . $n)->getHyperlink()->setUrl($r['link']);
      $n++;
    }
    foreach (['A' => 14, 'B' => 11, 'C' => 30, 'D' => 70, 'E' => 12, 'F' => 20, 'G' => 14, 'H' => 12, 'I' => 70, 'J' => 60] as $colonna => $larghezza) {
      $foglio->getColumnDimension($colonna)->setWidth($larghezza);
    }
    $foglio->setAutoFilter('A1:J' . max(1, $n - 1));
    ob_start();
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');
    return ob_get_clean();
  }

  /**
   * Tabella del registro, nella pagina dell'obbligo.
   */
  public static function build(): array {
    $e = fn($s) => Html::escape((string) $s);
    $righe = self::righe();
    $html = '<p>Registro delle richieste di accesso documentale, civico e civico generalizzato, con oggetto, data della richiesta, esito e data della decisione (delibera ANAC n. 1309/2016, § 9), aggiornato automaticamente dalle richieste pubblicate. I dati personali non sono riportati.</p>';
    $formati = ['csv' => 'CSV', 'json' => 'JSON'];
    if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
      $formati = ['csv' => 'CSV', 'xlsx' => 'XLSX', 'json' => 'JSON'];
    }
    $collegamenti = '';
    foreach ($formati as $formato => $etichetta) {
      $collegamenti .= '<a class="btn btn-outline-primary btn-sm me-2 mb-2" href="' . $e(Url::fromRoute('custom_config_keryx.dati_accessi', ['formato' => $formato])->toString()) . '" download>Scarica il registro (' . $etichetta . ')</a>';
    }
    $html .= '<p class="mb-3">' . $collegamenti . '</p>';
    if (!$righe) {
      $html .= '<p><em>Nessuna richiesta di accesso registrata.</em></p>';
    }
    else {
      $html .= '<div class="table-responsive"><table class="table table-sm"><thead><tr>';
      foreach (['Data della richiesta', 'Protocollo', 'Tipologia', 'Oggetto', 'Esito', 'Data della decisione', 'Giorni', 'Motivazione'] as $th) {
        $html .= '<th scope="col">' . $th . '</th>';
      }
      $html .= '</tr></thead><tbody>';
      foreach ($righe as $r) {
        $html .= '<tr><td>' . $e($r['data_richiesta']) . '</td><td>' . $e($r['protocollo']) . '</td><td>' . $e($r['tipologia']) . '</td><td><a href="' . $e($r['url']) . '">' . $e($r['oggetto'] ?: $r['titolo']) . '</a></td><td>' . $e($r['esito']) . '</td><td>' . $e($r['data_decisione']) . '</td><td>' . $e($r['giorni']) . '</td><td>' . $e($r['motivazione']) . '</td></tr>';
      }
      $html .= '</tbody></table></div>';
    }
    $build = [
      '#markup' => Markup::create('<section class="section pt-4 pb-0 full-width custom-config-keryx-accessi"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
      '#weight' => 100,
    ];
    (new CacheableMetadata())->addCacheTags(['node_list:documento'])->addCacheContexts(['user.permissions'])->applyTo($build);
    return $build;
  }

}
