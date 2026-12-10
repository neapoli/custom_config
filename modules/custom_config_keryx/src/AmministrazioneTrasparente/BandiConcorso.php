<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\Datetime\DrupalDateTime;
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
 * Le scuole di norma non bandiscono concorsi (delibera ANAC 430/2016, all. 2: l'art.
 * 19 non è tra i loro obblighi): l'impostazione è vuota per impostazione predefinita
 * (update 10022) e va usata solo per veri bandi di reclutamento. Gli avvisi di
 * selezione per incarichi a personale interno o esterno non sono reclutamento (artt.
 * 15 e 18, PerlaPA); nemmeno gli interpelli per le supplenze. Sono
 * atti dell'albo (pubblicità legale, L. 69/2009 art. 32): con le tipologie
 * scelte nelle impostazioni (scheda Albo online) restano all'albo per il
 * periodo ordinario; alla fine il cron, invece di spubblicarli, assegna
 * l'obbligo 9467 e la scadenza dei cinque anni, e keryx li elenca come ogni
 * documento di Amministrazione Trasparente. Esclusi verbali e graduatorie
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
   * Indica se il documento ha una delle tipologie di "Bandi di concorso".
   */
  public static function inTipologia(NodeInterface $node): bool {
    $tid = (int) ($node->hasField('field_tipologia_documento') ? $node->get('field_tipologia_documento')->target_id : 0);
    return $tid && in_array($tid, self::tipologieTid(), TRUE);
  }

  /**
   * Fine della pubblicazione in Amministrazione Trasparente (art. 8, c. 3).
   *
   * Cinque anni dal 1° gennaio dell'anno successivo a quello di pubblicazione:
   * un atto pubblicato nell'anno A resta fino al 31/12 dell'anno A+5.
   */
  public static function scadenzaAt(NodeInterface $node): DrupalDateTime {
    $anno = (int) (new DrupalDateTime('@' . $node->getCreatedTime()))->setTimezone(new \DateTimeZone('Europe/Rome'))->format('Y');
    return new DrupalDateTime(($anno + 6) . '-01-01 00:00:00', 'Europe/Rome');
  }

  /**
   * Fine del periodo d'albo: l'atto passa in "Bandi di concorso".
   *
   * Prende l'obbligo 9467 e la scadenza dei cinque anni; da questo momento è un
   * documento di Amministrazione Trasparente e keryx lo elenca nella pagina
   * dell'obbligo (non è più nell'albo, che mostra gli atti senza obbligo).
   *
   * @return bool
   *   TRUE se l'atto è passato in AT, FALSE se i cinque anni sono già trascorsi.
   */
  public static function passaInAt(NodeInterface $node): bool {
    $scadenza = self::scadenzaAt($node);
    if ($scadenza->getTimestamp() <= \Drupal::time()->getRequestTime()) {
      return FALSE;
    }
    $utc = (clone $scadenza)->setTimezone(new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE));
    $node->set('field_obbligo_di_pubblicazione', self::OBBLIGO);
    $node->set('field_data_oblio', $utc->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT));
    $node->setNewRevision(TRUE);
    $node->setRevisionCreationTime(\Drupal::time()->getRequestTime());
    $node->setRevisionLogMessage('Fine della pubblicazione all\'albo: atto passato in Amministrazione Trasparente, Bandi di concorso (D.Lgs. 33/2013, art. 19), pubblicato fino al ' . $scadenza->modify('-1 day')->format('d/m/Y') . ' (art. 8, c. 3).');
    $node->save();
    return TRUE;
  }

}
