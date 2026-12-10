<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;

/**
 * Servizi erogati > Servizi in rete (D.Lgs. 82/2005, art. 7, c. 3).
 *
 * "Per i servizi in rete, i soggetti di cui all'articolo 2, comma 2, consentono agli
 * utenti di esprimere la soddisfazione rispetto alla qualità, anche in termini di
 * fruibilità, accessibilità e tempestività, del servizio reso all'utente stesso e
 * pubblicano sui propri siti i dati risultanti, ivi incluse le statistiche di utilizzo."
 *
 * La pagina elenca i servizi in rete dell'Istituto: il sito e i servizi pubblicati con
 * un canale digitale (pulsante di accesso della scheda servizio). Risultati della
 * rilevazione e statistiche di utilizzo sono nelle impostazioni (servizi_rete_*): finché
 * mancano, la pagina dice che la rilevazione non è ancora attiva, senza dichiarare dati
 * che non ci sono.
 */
class ServiziInRete {

  /**
   * Obbligo keryx "Servizi in rete".
   */
  const OBBLIGO = 9536;

  /**
   * Render array con l'elenco dei servizi in rete e lo stato della rilevazione.
   */
  public static function build(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $config = \Drupal::config('custom_config_keryx.settings');
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:servizio'])->addCacheContexts(['url.site'])->addCacheableDependency($config);
    $e = fn($s) => Html::escape((string) $s);
    $link = fn(string $url, string $testo) => '<a href="' . $e($url) . '">' . $e($testo) . '</a>';

    $righe = '<tr><td>Sito istituzionale</td><td>Informazioni, documenti, Albo online e Amministrazione Trasparente dell\'Istituto.</td><td>'
      . $link(\Drupal\Core\Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString(), \Drupal::request()->getHost()) . '</td><td>Libero</td></tr>';
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'servizio')
      ->condition('status', NodeInterface::PUBLISHED)
      ->sort('title')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $servizio) {
      $canale = '';
      foreach ($servizio->get('field_azione')->referencedEntities() as $azione) {
        if ($azione->hasField('field_call_to_action') && !$azione->get('field_call_to_action')->isEmpty()) {
          $canale = (string) $azione->get('field_call_to_action')->first()->getUrl()->toString();
          break;
        }
      }
      if ($canale === '') {
        continue;
      }
      $accesso = implode(', ', array_map(fn($t) => $t->label(), $servizio->get('field_tipologia_autenticazione')->referencedEntities())) ?: 'Libero';
      $nome = $link($servizio->toUrl()->toString(), $servizio->label())
        . ($servizio->hasField('field_attivo') && !$servizio->get('field_attivo')->value ? '<br><small>Servizio attivo solo nei periodi previsti</small>' : '');
      $righe .= '<tr><td>' . $nome . '</td><td>' . $e($servizio->get('field_abstract')->value) . '</td><td>'
        . $link($canale, parse_url($canale, PHP_URL_HOST) ?: $canale) . '</td><td>' . $e($accesso) . '</td></tr>';
    }

    $rilevazione = trim((string) $config->get('servizi_rete_rilevazione'));
    $statistiche = trim((string) $config->get('servizi_rete_statistiche_url'));
    $markup = '<p>Servizi in rete dell\'Istituto (D.Lgs. 82/2005, art. 7, c. 3).</p>'
      . '<div class="table-responsive"><table class="table table-striped"><caption>Servizi in rete</caption><thead><tr>'
      . '<th scope="col">Servizio</th><th scope="col">Descrizione</th><th scope="col">Accesso online</th><th scope="col">Autenticazione</th>'
      . '</tr></thead><tbody>' . $righe . '</tbody></table></div>'
      . '<h3 class="h5 mt-4">Soddisfazione degli utenti e statistiche di utilizzo</h3>'
      . ($rilevazione !== '' ? '<p>' . $e($rilevazione) . '</p>' : '<p>La rilevazione della soddisfazione degli utenti sui servizi in rete non è ancora attiva: i risultati saranno pubblicati in questa pagina.</p>')
      . ($statistiche !== '' ? '<p>' . $link($statistiche, 'Statistiche di utilizzo del sito') . '</p>' : '<p>Le statistiche di utilizzo del sito non sono ancora disponibili.</p>');

    $build = ['#markup' => '<div class="container-xxl my-4 custom-config-keryx-servizi-rete">' . $markup . '</div>', '#weight' => 50];
    $cache->applyTo($build);
    return $build;
  }

}
