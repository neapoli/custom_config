<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;

/**
 * Organizzazione > Telefono e posta elettronica (D.Lgs. 33/2013, art. 13, c. 1, lett. d).
 *
 * La norma chiede "l'elenco dei numeri di telefono nonché delle caselle di posta
 * elettronica istituzionali e delle caselle di posta elettronica certificata
 * dedicate, cui il cittadino possa rivolgersi per qualsiasi richiesta inerente i
 * compiti istituzionali"; la griglia di attestazione ANAC lo chiama "elenco
 * completo". keryx mostra solo la sede legale: qui tutte le sedi e i plessi (luoghi
 * pubblicati, con le scuole che ospitano) e le caselle degli uffici, ricavati dagli
 * stessi dati dell'articolazione degli uffici. Nessun nome di persona.
 */
class Recapiti {

  /**
   * Obbligo keryx "Telefono e posta elettronica".
   */
  const OBBLIGO = 9447;

  /**
   * Render array per la pagina dell'obbligo.
   */
  public static function build(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:luogo', 'node_list:struttura_organizzativa', 'node_list:persona']);
    $e = fn($s) => Html::escape((string) $s);
    $mail = fn($m) => '<a href="mailto:' . $e($m) . '">' . $e($m) . '</a>';
    $tel = function (?string $numero) use ($e): string {
      $numero = trim((string) $numero);
      if ($numero === '') {
        return '';
      }
      $cifre = preg_replace('/^(0039|39)(?=[03])/', '', preg_replace('/\D/', '', $numero));
      return '<a href="tel:' . $e($cifre) . '">' . $e($numero) . '</a>';
    };

    // Scuole ospitate da ciascun luogo.
    $scuole = [];
    foreach ($storage->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]) as $struttura) {
      if ($struttura->get('field_tipologia_struttura')->entity?->label() !== 'Scuola/istituto') {
        continue;
      }
      foreach ($struttura->get('field_luoghi')->referencedEntities() as $luogo) {
        $scuole[$luogo->id()][] = $struttura->label();
      }
    }

    // Sedi e plessi: sede legale per prima.
    $luoghi = $storage->loadByProperties(['type' => 'luogo', 'status' => 1]);
    uasort($luoghi, fn(NodeInterface $a, NodeInterface $b) => [(int) !$a->get('field_sede_legale')->value, $a->label()] <=> [(int) !$b->get('field_sede_legale')->value, $b->label()]);
    $pec = [];
    $righe = '';
    foreach ($luoghi as $luogo) {
      $indirizzo = $luogo->get('field_indirizzo')->first();
      $via = $indirizzo ? trim($indirizzo->address_line1 . ', ' . $indirizzo->postal_code . ' ' . $indirizzo->locality . ($indirizzo->administrative_area ? ' (' . $indirizzo->administrative_area . ')' : ''), ', ') : '';
      $email = array_unique(array_filter(array_map(fn($v) => mb_strtolower(trim((string) $v['value'])), $luogo->get('field_email')->getValue())));
      if ($luogo->get('field_pec')->value) {
        $pec[] = mb_strtolower(trim($luogo->get('field_pec')->value));
      }
      $nome = '<a href="' . $e($luogo->toUrl()->toString()) . '">' . $e($luogo->label()) . '</a>'
        . ($luogo->get('field_sede_legale')->value ? '<br><small>Sede legale</small>' : '')
        . (!empty($scuole[$luogo->id()]) ? '<br><small>' . $e(implode(', ', $scuole[$luogo->id()])) . '</small>' : '');
      $righe .= '<tr><td>' . $nome . '</td><td>' . $e($via) . '</td><td>' . $tel($luogo->get('field_telefono')->value) . '</td><td>' . implode('<br>', array_map($mail, $email)) . '</td></tr>';
    }

    // Uffici: gli stessi dati dell'articolazione degli uffici (art. 13, c. 1, lett. b).
    $dati = Articolazione::dati();
    $cache->addCacheableDependency($dati['cache']);
    $uffici = '';
    foreach ($dati['organi'] as $organo) {
      foreach ($organo['uffici'] as $ufficio) {
        $uffici .= '<tr><td><a href="' . $e($ufficio['url']) . '">' . $e($ufficio['denominazione']) . '</a></td><td>' . $tel($ufficio['contatti']['recapitoTelefonico'] ?? '') . '</td><td>' . implode('<br>', array_map($mail, $ufficio['email'])) . '</td></tr>';
        if (!empty($ufficio['contatti']['postaElettronicaCertificata'])) {
          $pec[] = $ufficio['contatti']['postaElettronicaCertificata'];
        }
      }
    }
    $pec = array_values(array_unique($pec));

    $markup = '<div class="container-xxl my-4 custom-config-keryx-recapiti">'
      . '<p>Numeri di telefono e caselle di posta elettronica istituzionali e certificata a cui rivolgersi per qualsiasi richiesta inerente ai compiti istituzionali (D.Lgs. 33/2013, art. 13, c. 1, lett. d).</p>'
      . ($pec ? '<p><strong>Posta elettronica certificata (PEC):</strong> ' . implode(', ', array_map($mail, $pec)) . '</p>' : '')
      . '<h3 class="h5 mt-4">Sedi e plessi</h3>'
      . '<div class="table-responsive"><table class="table table-striped"><caption>Sedi e plessi dell\'Istituto</caption><thead><tr><th scope="col">Sede</th><th scope="col">Indirizzo</th><th scope="col">Telefono</th><th scope="col">E-mail</th></tr></thead><tbody>' . $righe . '</tbody></table></div>'
      . ($uffici ? '<h3 class="h5 mt-4">Uffici</h3><div class="table-responsive"><table class="table table-striped"><caption>Recapiti degli uffici</caption><thead><tr><th scope="col">Ufficio</th><th scope="col">Telefono</th><th scope="col">E-mail</th></tr></thead><tbody>' . $uffici . '</tbody></table></div>' : '')
      . '</div>';

    $build = ['#markup' => $markup, '#weight' => 50];
    $cache->applyTo($build);
    return $build;
  }

}
