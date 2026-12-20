<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Controlli e rilievi > Organi di revisione amministrativa e contabile (obbligo 9530).
 *
 * Schema ANAC dell'art. 31 D.Lgs. 33/2013 (delibera 495/2024, all. 3, sostituito dalla
 * delibera 481/2025; obbligatorio dalla fine del periodo transitorio, art. 48, c. 5):
 * due elenchi distinti, "Relazioni degli organi di revisione amministrativa e contabile
 * al bilancio di previsione o budget e alle relative variazioni" e "… al conto consuntivo
 * o al bilancio di esercizio", con data di pubblicazione e link al documento per ciascuna
 * relazione. Gli elenchi si compongono da soli dai documenti pubblicati collegati alla
 * voce, classificati dal titolo; gli altri verbali (verifiche di cassa, certificazioni
 * dei contratti integrativi) restano nell'elenco dei documenti di keryx.
 */
final class OrganiRevisione {

  const OBBLIGO = 9530;

  /**
   * Sezioni dello schema: chiave, titolo, espressione sul titolo del documento.
   */
  const SEZIONI = [
    'previsione' => [
      'Relazioni degli organi di revisione amministrativa e contabile al bilancio di previsione o budget e alle relative variazioni',
      '/programma\s+annuale|bilancio\s+di\s+previsione|\bbudget\b|variazion/iu',
    ],
    'consuntivo' => [
      'Relazioni degli organi di revisione amministrativa e contabile al conto consuntivo o al bilancio di esercizio',
      '/conto\s+consuntivo|bilancio\s+di\s+esercizio|rendiconto/iu',
    ],
  ];

  /**
   * Relazioni pubblicate per sezione, dalla più recente.
   *
   * @return array
   *   Sezione => righe con data (Y-m-d), titolo, url.
   */
  public static function righe(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO)
      ->sort('created', 'DESC')
      ->execute();
    $righe = array_fill_keys(array_keys(self::SEZIONI), []);
    $fuso = new \DateTimeZone('Europe/Rome');
    foreach ($storage->loadMultiple($ids) as $n) {
      foreach (self::SEZIONI as $chiave => [, $regola]) {
        if (preg_match($regola, $n->label())) {
          $righe[$chiave][] = [
            'data' => (new \DateTimeImmutable('@' . $n->getCreatedTime()))->setTimezone($fuso)->format('Y-m-d'),
            'titolo' => trim(preg_replace('/\s+/u', ' ', $n->label())),
            'url' => $n->toUrl('canonical', ['absolute' => TRUE])->toString(),
          ];
          break;
        }
      }
    }
    return $righe;
  }

  /**
   * Render array con i due elenchi dello schema ANAC.
   */
  public static function build(): array {
    $righe = self::righe();
    $html = '<p>Relazioni dei revisori dei conti secondo lo schema di pubblicazione ANAC dell\'art. 31 del D.Lgs. 33/2013 (delibera ANAC n. 495/2024, allegato 3, come modificato dalla delibera n. 481/2025), aggiornate automaticamente dai verbali pubblicati. Gli altri verbali dei revisori (verifiche di cassa, certificazioni dei contratti integrativi) sono elencati in fondo alla pagina.</p>';
    $collegamenti = '';
    foreach (['csv' => 'CSV', 'json' => 'JSON'] as $formato => $etichetta) {
      $collegamenti .= '<a class="btn btn-outline-primary btn-sm me-2 mb-2" href="' . Html::escape(Url::fromRoute('custom_config_keryx.dati_art31', ['formato' => $formato])->toString()) . '" download>Scarica gli elenchi (' . $etichetta . ')</a>';
    }
    $html .= '<p class="mb-3">' . $collegamenti . '</p>';
    foreach (self::SEZIONI as $chiave => [$titolo]) {
      $html .= '<h3 class="h5 mt-4">' . Html::escape($titolo) . '</h3>';
      if (!$righe[$chiave]) {
        $html .= '<p><em>Nessuna relazione pubblicata.</em></p>';
        continue;
      }
      $html .= '<div class="table-responsive"><table class="table table-sm"><thead><tr><th scope="col">Data di pubblicazione</th><th scope="col">Documento</th></tr></thead><tbody>';
      foreach ($righe[$chiave] as $r) {
        $html .= '<tr><td>' . date('d/m/Y', strtotime($r['data'])) . '</td><td><a href="' . Html::escape($r['url']) . '">' . Html::escape($r['titolo']) . '</a></td></tr>';
      }
      $html .= '</tbody></table></div>';
    }
    $build = [
      '#markup' => Markup::create('<section class="section pt-4 pb-0 full-width custom-config-keryx-art31"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
      '#weight' => 100,
    ];
    (new CacheableMetadata())->addCacheTags(['node_list:documento'])->addCacheContexts(['user.permissions'])->applyTo($build);
    return $build;
  }

  /**
   * Righe piatte per l'esportazione.
   */
  public static function esporta(): array {
    $out = [];
    foreach (self::righe() as $chiave => $voci) {
      foreach ($voci as $r) {
        $out[] = ['sezione' => self::SEZIONI[$chiave][0], 'data_pubblicazione' => $r['data'], 'documento' => $r['titolo'], 'url' => $r['url']];
      }
    }
    return $out;
  }

  /**
   * CSV con separatore punto e virgola e BOM, come gli altri dati strutturati.
   */
  public static function csv(): string {
    $h = fopen('php://temp', 'r+');
    fputcsv($h, ['Sezione', 'Data di pubblicazione', 'Documento', 'Link'], ';', '"', '');
    foreach (self::esporta() as $r) {
      fputcsv($h, [$r['sezione'], date('d/m/Y', strtotime($r['data_pubblicazione'])), $r['documento'], $r['url']], ';', '"', '');
    }
    rewind($h);
    return "\xEF\xBB\xBF" . stream_get_contents($h);
  }

}
