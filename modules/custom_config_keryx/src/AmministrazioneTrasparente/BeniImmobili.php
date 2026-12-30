<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;

/**
 * Beni immobili e gestione patrimonio > Patrimonio immobiliare (D.Lgs. 33/2013, art. 30).
 *
 * Art. 30, nel testo modificato dal D.Lgs. 97/2016: "informazioni identificative degli
 * immobili posseduti e di quelli detenuti" (delibera ANAC 1310/2016, allegato 1). La
 * scuola di norma non possiede immobili ma detiene gli edifici dei plessi, che l'ente
 * locale realizza, fornisce e mantiene (L. 23/1996, art. 3, c. 1): il messaggio di
 * keryx "L'istituto non possiede e/o detiene immobili" sarebbe falso. L'elenco si
 * ricava dai luoghi pubblicati (sede legale per prima), con le scuole che ospitano;
 * i locali all'indirizzo di un edificio in elenco (aule, laboratori) non compaiono;
 * proprietario e titolo di detenzione sono nelle impostazioni (beni_immobili_*).
 */
class BeniImmobili {

  /**
   * Obbligo keryx "Patrimonio immobiliare".
   */
  const OBBLIGO = 9527;

  /**
   * Titolo di detenzione predefinito.
   */
  const TITOLO = 'Edificio scolastico messo a disposizione dall\'ente locale competente, che ne cura realizzazione, fornitura e manutenzione (L. 23/1996, art. 3, c. 1)';

  /**
   * Render array con l'elenco degli immobili detenuti.
   */
  public static function build(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $config = \Drupal::config('custom_config_keryx.settings');
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:luogo', 'node_list:struttura_organizzativa'])->addCacheableDependency($config);
    $e = fn($s) => Html::escape((string) $s);
    $proprietario = trim((string) $config->get('beni_immobili_proprietario')) ?: 'Ente locale competente (L. 23/1996, art. 3)';
    $titolo = trim((string) $config->get('beni_immobili_titolo')) ?: self::TITOLO;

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

    $luoghi = $storage->loadByProperties(['type' => 'luogo', 'status' => 1]);
    uasort($luoghi, fn(NodeInterface $a, NodeInterface $b) => [(int) !$a->get('field_sede_legale')->value, $a->label()] <=> [(int) !$b->get('field_sede_legale')->value, $b->label()]);
    // Aule, laboratori e altri locali di un edificio già in elenco non sono immobili a sé.
    $via = fn(NodeInterface $l) => mb_strtolower(preg_replace('/\W+/u', ' ', $l->get('field_indirizzo')->address_line1 . ' ' . $l->get('field_indirizzo')->locality));
    $edificio = fn(NodeInterface $l) => $l->get('field_sede_legale')->value || $l->get('field_tipologia_luogo')->entity?->label() === 'Edificio scolastico';
    $indirizzi = array_map($via, array_filter($luoghi, $edificio));
    $luoghi = array_filter($luoghi, fn(NodeInterface $l) => $edificio($l) || $l->get('field_tipologia_luogo')->entity?->label() === 'Palestra' || trim($via($l)) === '' || !in_array($via($l), $indirizzi, TRUE));
    $righe = '';
    foreach ($luoghi as $luogo) {
      $indirizzo = $luogo->get('field_indirizzo')->first();
      $strada = $indirizzo ? trim($indirizzo->address_line1 . ', ' . $indirizzo->postal_code . ' ' . $indirizzo->locality . ($indirizzo->administrative_area ? ' (' . $indirizzo->administrative_area . ')' : ''), ', ') : '';
      $uso = array_filter([
        $luogo->get('field_sede_legale')->value ? 'Sede legale' : '',
        !empty($scuole[$luogo->id()]) ? implode(', ', $scuole[$luogo->id()]) : '',
      ]);
      $righe .= '<tr>'
        . '<td><a href="' . $e($luogo->toUrl()->toString()) . '">' . $e($luogo->label()) . '</a></td>'
        . '<td>' . $e($strada) . '</td>'
        . '<td>' . $e(implode(' – ', $uso)) . '</td>'
        . '<td>' . $e($proprietario) . '</td>'
        . '<td>' . $e($titolo) . '</td>'
        . '</tr>';
    }

    if (!$righe) {
      $markup = '<p>Nessun immobile posseduto o detenuto risulta pubblicato.</p>';
    }
    else {
      $markup = '<p>L\'Istituto non è proprietario di immobili. Detiene gli edifici in cui si svolgono le attività scolastiche, elencati di seguito (D.Lgs. 33/2013, art. 30).</p>'
        . '<div class="table-responsive"><table class="table table-striped"><caption>Immobili detenuti dall\'Istituto</caption><thead><tr>'
        . '<th scope="col">Immobile</th><th scope="col">Indirizzo</th><th scope="col">Utilizzo</th><th scope="col">Proprietario</th><th scope="col">Titolo di detenzione</th>'
        . '</tr></thead><tbody>' . $righe . '</tbody></table></div>';
    }

    $build = ['#markup' => '<div class="container-xxl my-4 custom-config-keryx-beni-immobili">' . $markup . '</div>', '#weight' => 50];
    $cache->applyTo($build);
    return $build;
  }

}
