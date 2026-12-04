<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Render\Markup;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\node\NodeInterface;

/**
 * Bandi di concorso (D.Lgs. 33/2013, art. 19).
 *
 * "Fermi restando gli altri obblighi di pubblicità legale", si pubblicano i
 * bandi per il reclutamento, a qualsiasi titolo, di personale presso
 * l'amministrazione, i criteri di valutazione della Commissione, le tracce
 * delle prove e le graduatorie finali (c. 1), per cinque anni dal 1° gennaio
 * successivo (art. 8, c. 3).
 *
 * Nella scuola: interpelli per le supplenze, avvisi di selezione del
 * personale (interno o esterno) e graduatorie finali delle selezioni. Sono
 * atti dell'albo (pubblicità legale, L. 69/2009 art. 32): con le tipologie
 * scelte nelle impostazioni (scheda Albo online) restano all'albo per il
 * periodo ordinario e poi, ancora pubblicati, nella pagina dell'obbligo 9467
 * fino alla scadenza dei cinque anni. Esclusi verbali e graduatorie
 * provvisorie (non richiesti dall'art. 19; Garante, Linee guida 243/2014) e i
 * decreti di incarico (artt. 15 e 18, PerlaPA).
 */
class BandiConcorso {

  /**
   * Obbligo keryx "Bandi di concorso".
   */
  const OBBLIGO = 9467;

  /**
   * Nomi delle tipologie scelte nelle impostazioni.
   *
   * @return string[]
   */
  public static function tipologie(): array {
    return \Drupal::config('custom_config_keryx.settings')->get('tipologie_bandi_concorso') ?? [];
  }

  /**
   * Id dei termini delle tipologie scelte.
   *
   * @return int[]
   */
  public static function tipologieTid(): array {
    $nomi = self::tipologie();
    if (!$nomi) {
      return [];
    }
    $ids = \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)
      ->condition('vid', 'tipologia_documenti')
      ->condition('name', $nomi, 'IN')
      ->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * Inizio del periodo di pubblicazione: il 1° gennaio di cinque anni fa.
   *
   * Un atto pubblicato nell'anno A resta fino al 31/12 dell'anno A+5 (art. 8,
   * c. 3): nell'anno N sono ancora da pubblicare quelli dal 1° gennaio N-5.
   */
  public static function inizioPeriodo(): DrupalDateTime {
    return new DrupalDateTime(((int) date('Y') - 5) . '-01-01 00:00:00');
  }

  /**
   * Indica se il documento è un atto di "Bandi di concorso" ancora nei cinque anni.
   */
  public static function daTenere(NodeInterface $node): bool {
    $tid = (int) ($node->hasField('field_tipologia_documento') ? $node->get('field_tipologia_documento')->target_id : 0);
    return $tid && in_array($tid, self::tipologieTid(), TRUE) && $node->getCreatedTime() >= self::inizioPeriodo()->getTimestamp();
  }

  /**
   * Atti pubblicati da elencare nella pagina dell'obbligo.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public static function atti(): array {
    $tids = self::tipologieTid();
    if (!$tids) {
      return [];
    }
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'documento')
      ->condition('status', NodeInterface::PUBLISHED)
      ->condition('field_tipologia_documento', $tids, 'IN')
      ->condition('created', self::inizioPeriodo()->getTimestamp(), '>=')
      ->notExists('field_obbligo_di_pubblicazione')
      ->sort('created', 'DESC')
      ->execute();
    return $storage->loadMultiple($ids);
  }

  /**
   * Tabella degli atti per la pagina dell'obbligo 9467.
   */
  public static function build(): array {
    $atti = self::atti();
    $cache = (new CacheableMetadata())
      ->addCacheTags(['node_list:documento'])
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->setCacheMaxAge(86400);
    $build = [];
    if ($atti) {
      $e = fn($s) => Html::escape((string) $s);
      $righe = '';
      foreach ($atti as $atto) {
        $righe .= '<tr><td>' . date('d/m/Y', $atto->getCreatedTime()) . '</td>'
          . '<td>' . $e($atto->get('field_protocollo')->value) . '</td>'
          . '<td><a href="' . $e($atto->toUrl()->toString()) . '">' . $e($atto->label()) . '</a></td>'
          . '<td>' . $e($atto->get('field_tipologia_documento')->entity?->label()) . '</td></tr>';
      }
      $build = [
        '#markup' => Markup::create('<div class="table-responsive mb-4"><table class="table table-striped"><caption>Interpelli, avvisi di selezione del personale e graduatorie finali pubblicati all\'Albo online negli ultimi cinque anni (D.Lgs. 33/2013, artt. 8, c. 3, e 19)</caption><thead><tr><th scope="col">Data di pubblicazione</th><th scope="col">Prot.</th><th scope="col">Atto</th><th scope="col">Tipologia</th></tr></thead><tbody>' . $righe . '</tbody></table></div>'),
        '#weight' => -10,
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

}
