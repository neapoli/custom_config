<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;

/**
 * Bandi di gara e contratti > Documenti di gara (obbligo 9580): documenti senza CIG.
 *
 * La vista di keryx raggruppa i documenti di gara per CIG, con il collegamento alla
 * BDNCP di ogni procedura (delibera ANAC 264/2023, all. 1): un documento pubblicato
 * senza CIG non vi compare e resterebbe irraggiungibile dalla pagina. Sotto la vista
 * si elencano quindi i documenti pubblicati con questo obbligo e senza CIG, dal più
 * recente, finché la segreteria non inserisce il CIG.
 */
class DocumentiGara {

  const OBBLIGO = 9580;

  /**
   * Render array con l'elenco, vuoto se tutti i documenti hanno il CIG.
   */
  public static function senzaCig(): array {
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:documento']);
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $query = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', NodeInterface::PUBLISHED)
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO);
    $query->condition($query->orConditionGroup()->notExists('field_cig')->condition('field_cig', ''));
    $ids = $query->execute();
    if (!$ids) {
      $build = [];
      $cache->applyTo($build);
      return $build;
    }
    $nodi = $storage->loadMultiple($ids);
    $data = fn(NodeInterface $n) => (string) ($n->get('field_data_inizio')->value ?: date('Y-m-d', $n->getCreatedTime()));
    uasort($nodi, fn($a, $b) => [$data($b), $b->id()] <=> [$data($a), $a->id()]);
    $e = fn($s) => Html::escape((string) $s);
    $righe = '';
    foreach ($nodi as $n) {
      $d = substr($data($n), 0, 10);
      $righe .= '<tr><td>' . $e(date('d/m/Y', strtotime($d . ' 12:00:00'))) . '</td>'
        . '<td><a href="' . $e($n->toUrl()->toString()) . '">' . $e($n->label()) . '</a></td>'
        . '<td>' . $e($n->hasField('field_protocollo') ? $n->get('field_protocollo')->value : '') . '</td>'
        . '<td>' . $e($n->get('field_tipologia_documento')->entity?->label()) . '</td></tr>';
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mt-5']],
      // Stesso contenitore con i margini della pagina degli altri elenchi di AT.
      '#prefix' => '<section class="section pt-0 pb-0 full-width custom-config-keryx-senza-cig"><div class="container"><div class="row variable-gutters"><div class="col-12">',
      '#suffix' => '</div></div></div></section>',
      'titolo' => ['#markup' => '<h3 class="h4">' . t('Documenti di gara senza CIG') . '</h3>'],
      'testo' => ['#markup' => '<p>' . t('Documenti di gara pubblicati in cui non è indicato il codice identificativo di gara (CIG), quindi non raggruppati per procedura qui sopra né collegati alla BDNCP: dal più recente.') . '</p>'],
      'tabella' => ['#markup' => '<div class="table-responsive"><table class="table table-striped"><caption class="visually-hidden">' . t('Documenti di gara senza CIG') . '</caption><thead><tr><th scope="col">Data</th><th scope="col">' . t('Documento') . '</th><th scope="col">' . t('Protocollo') . '</th><th scope="col">' . t('Tipologia') . '</th></tr></thead><tbody>' . $righe . '</tbody></table></div>'],
    ];
    foreach ($nodi as $n) {
      $cache->addCacheableDependency($n);
    }
    $cache->applyTo($build);
    return $build;
  }

}
