<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\node\NodeInterface;

/**
 * Situazione per annualità delle voci che possono restare senza atti.
 *
 * Per ogni anno dei cinque di pubblicazione (D.Lgs. 33/2013, art. 8, c. 3): i
 * documenti con l'obbligo pubblicati in quell'anno oppure, se la scuola lo ha
 * confermato nelle impostazioni di keryx, la dichiarazione che non sono stati
 * adottati atti; senza conferma la riga resta "in corso di verifica", così il
 * sito non dichiara nulla che la scuola non abbia confermato.
 *
 * Voci: Sovvenzioni, contributi, sussidi, vantaggi economici (artt. 26 e 27).
 */
class Annualita {

  /**
   * Obblighi gestiti: id => [titolo breve, introduzione, dichiarazione completa con %s
   * (gli anni confermati), dichiarazione breve del riquadro dell'anno].
   */
  const VOCI = [
    9520 => [
      'Criteri e modalità',
      'Atti con i quali l\'Istituto determina i criteri e le modalità per la concessione di sovvenzioni, contributi, sussidi ed ausili finanziari e per l\'attribuzione di vantaggi economici di qualunque genere a persone ed enti pubblici e privati (D.Lgs. 33/2013, art. 26, c. 1; L. 241/1990, art. 12).',
      'Non sono stati adottati atti relativi ai criteri e alle modalità di concessione di sovvenzioni, contributi, sussidi e vantaggi economici %s.',
      'Nessun atto adottato.',
    ],
    9521 => [
      'Atti di concessione',
      'Atti di concessione di sovvenzioni, contributi, sussidi ed ausili finanziari e di vantaggi economici di qualunque genere di importo superiore a 1.000 euro nell\'anno solare allo stesso beneficiario, con le informazioni sui beneficiari (D.Lgs. 33/2013, artt. 26, cc. 2-4, e 27). Non sono pubblicati i dati identificativi delle persone fisiche da cui si possano ricavare informazioni sullo stato di salute o sulla situazione di disagio economico-sociale (art. 26, c. 4).',
      'Non sono stati adottati atti di concessione di sovvenzioni, contributi, sussidi e vantaggi economici di importo superiore a 1.000 euro soggetti agli obblighi di pubblicazione %s (D.Lgs. 33/2013, art. 26, c. 2).',
      'Nessun atto di concessione sopra 1.000 €.',
    ],
  ];

  /**
   * Anni mostrati: l'anno in corso e i quattro precedenti.
   *
   * @return int[]
   */
  public static function anni(): array {
    $anno = (int) date('Y');
    return range($anno, $anno - 4);
  }

  /**
   * Anni confermati senza atti per un obbligo.
   *
   * @return int[]
   */
  public static function confermati(int $obbligo): array {
    $tutti = \Drupal::config('custom_config_keryx.settings')->get('annualita_nessun_atto') ?? [];
    return array_map('intval', $tutti[$obbligo] ?? []);
  }

  /**
   * Blocco "Situazione per annualità" della pagina dell'obbligo.
   */
  public static function build(int $obbligo): array {
    $e = fn($s) => Html::escape((string) $s);
    [, $intro, $frase, $breve] = self::VOCI[$obbligo];
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', NodeInterface::PUBLISHED)
      ->condition('field_obbligo_di_pubblicazione', $obbligo)
      ->sort('created', 'DESC')
      ->execute();
    $perAnno = [];
    foreach ($storage->loadMultiple($ids) as $nodo) {
      $perAnno[(int) date('Y', $nodo->getCreatedTime())][] = $nodo;
    }
    $confermati = self::confermati($obbligo);
    // Un riquadro per anno, affiancati (5 per riga su schermo largo, a capo su tablet e telefono).
    $schede = '';
    $dichiarati = [];
    foreach (self::anni() as $anno) {
      if (!empty($perAnno[$anno])) {
        $voci = implode('', array_map(fn($n) => '<li><a href="' . $e($n->toUrl()->toString()) . '">' . $e($n->label()) . '</a></li>', $perAnno[$anno]));
        $contenuto = '<ul class="list-unstyled mb-0 small">' . $voci . '</ul>';
      }
      elseif (in_array($anno, $confermati, TRUE)) {
        $contenuto = '<p class="mb-0 small">' . $e($breve) . '</p>';
        $dichiarati[] = $anno;
      }
      else {
        $contenuto = '<p class="mb-0 small text-secondary">Dato in corso di verifica.</p>';
      }
      $schede .= '<div class="col"><div class="card card-bg rounded shadow-sm h-100"><div class="card-body"><h3 class="card-title h5">' . $anno . '</h3>' . $contenuto . '</div></div></div>';
    }
    $html = '<p>' . $e($intro) . '</p>'
      . '<h2 class="visually-hidden">Situazione per annualità</h2>'
      . '<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-5 g-3 mb-4">' . $schede . '</div>';
    // Dichiarazione completa, una sola volta, per gli anni confermati senza atti.
    if ($dichiarati) {
      $ultimo = array_pop($dichiarati);
      $anni = $dichiarati ? 'negli anni ' . implode(', ', $dichiarati) . ' e ' . $ultimo : 'nell\'anno ' . $ultimo;
      $html .= '<p class="small">' . $e(sprintf($frase, $anni)) . '</p>';
    }
    $build = [
      '#markup' => Markup::create('<section class="section pt-5 pb-0 full-width custom-config-keryx-annualita"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
      '#weight' => 100,
    ];
    (new CacheableMetadata())
      ->addCacheTags(['node_list:documento'])
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->setCacheMaxAge(86400)
      ->applyTo($build);
    return $build;
  }

}
