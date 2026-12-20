<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

/**
 * Bandi di gara e contratti: voci della sezione "Obblighi precedenti il 31/12/2023".
 *
 * Gli atti delle procedure avviate prima del 2024 seguono la delibera ANAC
 * 1310/2016 (delibera 601/2023) e restano pubblicati 5 anni dal 1° gennaio
 * successivo (D.Lgs. 33/2013, art. 8, c. 3). keryx spegne i documenti alla
 * scadenza, non le voci: una voce rimasta senza documenti pubblicati
 * mostrerebbe "Nessun dato da pubblicare". Nel cron ogni voce della sezione
 * senza documenti pubblicati viene messa non pubblicata, e una voce non
 * pubblicata a cui viene collegato un documento pubblicato torna pubblicata.
 * La sezione resta com'è: si agisce solo sulle voci.
 */
class ObblighiAnte2024 {

  /**
   * Sotto-sezione "Obblighi precedenti il 31/12/2023".
   */
  const SEZIONE = 9123;

  /**
   * Allinea lo stato delle voci ai documenti pubblicati.
   *
   * @return string[]
   *   Le modifiche fatte, per il log.
   */
  public static function allinea(): array {
    $sezione = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load(self::SEZIONE);
    if (!$sezione || !$sezione->hasField('field_obblighi_di_pubblicazione')) {
      return [];
    }
    $fatti = [];
    foreach ($sezione->get('field_obblighi_di_pubblicazione')->referencedEntities() as $voce) {
      $pubblicati = (int) \Drupal::entityQuery('node')
        ->accessCheck(FALSE)
        ->condition('type', 'documento')
        ->condition('status', 1)
        ->condition('field_obbligo_di_pubblicazione', $voce->id())
        ->count()
        ->execute();
      if ($voce->isPublished() && !$pubblicati) {
        $voce->setUnpublished()->save();
        $fatti[] = $voce->id() . ' ' . $voce->label() . ': non pubblicata (nessun documento pubblicato)';
      }
      elseif (!$voce->isPublished() && $pubblicati) {
        $voce->setPublished()->save();
        $fatti[] = $voce->id() . ' ' . $voce->label() . ': pubblicata (' . $pubblicati . ' documenti pubblicati)';
      }
    }
    if ($fatti) {
      \Drupal::logger('custom_config_keryx')->notice('Obblighi precedenti il 31/12/2023: @fatti.', ['@fatti' => implode('; ', $fatti)]);
    }
    return $fatti;
  }

}
