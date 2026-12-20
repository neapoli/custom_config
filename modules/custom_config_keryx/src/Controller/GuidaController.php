<?php

namespace Drupal\custom_config_keryx\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\custom_config_keryx\Form\AlboSettingsAlter;
use Drupal\user\Entity\Role;

/**
 * Guida alla pubblicazione: cosa va all'Albo online, cosa in Amministrazione
 * Trasparente e cosa non si pubblica.
 *
 * Il testo è nel template custom-config-keryx-guida.html.twig; le regole che
 * il sito applica (durate, tipologie, responsabili) si leggono dalle
 * impostazioni della scheda "Albo online", così la guida resta allineata a
 * quello che il sito fa davvero.
 */
class GuidaController extends ControllerBase {

  /**
   * Pagina della guida.
   */
  public function pagina(): array {
    $config = $this->config(AlboSettingsAlter::SETTINGS);
    $tipologie = AlboSettingsAlter::tipologie();
    $elenco = fn(string $chiave) => array_values(array_intersect($config->get($chiave) ?? [], $tipologie));

    // Ruoli che consultano l'albo storico (l'amministratore li ha già tutti).
    $responsabili = [];
    foreach (Role::loadMultiple() as $ruolo) {
      if (!$ruolo->isAdmin() && !in_array($ruolo->id(), ['anonymous', 'authenticated'], TRUE) && $ruolo->hasPermission('access albo storico')) {
        $responsabili[] = $ruolo->label();
      }
    }

    $impostazioni = Url::fromRoute('keryx.settings');
    // Manuale per la segreteria in PDF (docs/manuale-at-e-albo-segreteria.pdf del modulo).
    $manuale = base_path() . \Drupal::service('extension.list.module')->getPath('custom_config_keryx') . '/docs/manuale-at-e-albo-segreteria.pdf';
    return [
      '#theme' => 'custom_config_keryx_guida',
      '#durata_ordinaria' => _custom_config_keryx_durata_ordinaria(),
      '#durata_massima' => _custom_config_keryx_durata_massima(),
      '#non_pubblicabili' => $elenco('tipologie_non_pubblicabili'),
      '#solo_at' => $elenco('tipologie_solo_at'),
      '#bandi_concorso' => $elenco('tipologie_bandi_concorso'),
      '#responsabili' => $responsabili,
      '#impostazioni_url' => $impostazioni->access() ? $impostazioni->toString() : NULL,
      '#manuale_url' => $manuale,
      '#cache' => [
        'tags' => ['config:' . AlboSettingsAlter::SETTINGS, 'config:user_role_list', 'taxonomy_term_list:' . AlboSettingsAlter::VOCABOLARIO],
        'contexts' => ['user.permissions'],
      ],
    ];
  }

}
