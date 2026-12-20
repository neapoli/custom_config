<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;

/**
 * Bandi di gara e contratti > Commissioni giudicatrici (obbligo 9581): dichiarazioni annuali.
 *
 * Riproduce il modulo PASW at_commissioni_giudicatrici: per ogni anno dal 2024 (le procedure
 * precedenti seguono la delibera ANAC 1310/2016, voce 9597) in cui non è pubblicata alcuna
 * nomina di commissione giudicatrice, la pagina dichiara "Nessuna commissione giudicatrice
 * nominata nell'anno …". L'anno in corso compare dal 10 gennaio, come su PASW. La
 * dichiarazione di un anno scompare da sola quando si collega a questa voce una nomina con
 * data di quell'anno. A differenza di PASW, che contava una sola categoria dell'albo, si
 * contano i documenti collegati alla voce, qualunque sia lo stato (una nomina non pubblicata
 * per i dati personali resta una commissione nominata).
 */
class CommissioniGiudicatrici {

  const OBBLIGO = 9581;

  const DAL = 2024;

  const DECORRENZA = '01-10';

  /**
   * Render array con le dichiarazioni, vuoto se ogni anno ha almeno una nomina.
   */
  public static function build(): array {
    $fuso = new \DateTimeZone('Europe/Rome');
    $oggi = new \DateTimeImmutable('now', $fuso);
    $anno = (int) $oggi->format('Y');
    $ultimo = $oggi->format('m-d') >= self::DECORRENZA ? $anno : $anno - 1;

    $anni = [];
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'documento')
      ->condition('field_obbligo_di_pubblicazione', self::OBBLIGO)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $n) {
      $data = $n->hasField('field_data_inizio') ? (string) $n->get('field_data_inizio')->value : '';
      $a = preg_match('/^(\d{4})-/', $data, $m) ? (int) $m[1] : (int) date('Y', $n->getCreatedTime());
      $anni[$a] = TRUE;
    }

    $voci = [];
    for ($a = $ultimo; $a >= self::DAL; $a--) {
      if (empty($anni[$a])) {
        $voci[] = '<li class="mb-3"><strong>' . t("Nessuna commissione giudicatrice nominata nell'anno @anno", ['@anno' => $a]) . '</strong><br>'
          . t("L'Istituto non ha avviato procedure con nomina di commissione giudicatrice ai sensi dell'art. 93 del D.Lgs. 36/2023.") . '</li>';
      }
    }

    // Valida fino al prossimo 10 gennaio o alla prossima modifica di un documento.
    $prossimo = new \DateTimeImmutable(($oggi->format('m-d') >= self::DECORRENZA ? $anno + 1 : $anno) . '-' . self::DECORRENZA . ' 00:00:00', $fuso);
    $cache = (new CacheableMetadata())
      ->addCacheTags(['node_list:documento'])
      ->setCacheMaxAge(max(60, $prossimo->getTimestamp() - $oggi->getTimestamp()));

    // Stesso contenitore con i margini della pagina degli altri elenchi di AT.
    $build = $voci ? [
      'lista' => ['#markup' => Markup::create('<section class="section pt-4 pb-0 full-width custom-config-keryx-commissioni"><div class="container"><div class="row variable-gutters"><div class="col-12"><ul class="list-unstyled mb-4">' . implode('', $voci) . '</ul></div></div></div></section>')],
    ] : [];
    $cache->applyTo($build);
    return $build;
  }

}
