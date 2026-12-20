<?php

namespace Drupal\custom_config_keryx\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\node\NodeInterface;
use Drupal\views\Plugin\views\query\QueryPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;

/**
 * Modulo del Documento: campo "Obbligo di pubblicazione" più compatto e completo.
 *
 * Keryx propone gli obblighi in un unico elenco alfabetico di caselle, con la descrizione
 * sotto ogni voce: il riquadro "Amministrazione trasparente" risulta lunghissimo. Qui:
 * - le voci sono raggruppate per sezione di 1° livello di Amministrazione trasparente, in
 *   riquadri richiudibili, aperti solo quelli con una voce già scelta (le descrizioni restano);
 * - le due voci "Pari opportunità e inclusione lavorativa" indicano la fase (affidamento,
 *   esecutiva), altrimenti identiche;
 * - il riquadro "Amministrazione trasparente" è aperto solo se il documento ha già un obbligo,
 *   e il titolo mostra le voci scelte;
 * - l'elenco di keryx (vista amministrazione_trasparente, display selezione_obbligo) esclude
 *   alcune voci "gestite automaticamente", tra cui 9580 Documenti di gara, che invece si
 *   collegano a mano: tornano selezionabili quelle con documenti (SELEZIONABILI);
 * - le voci già collegate al documento che l'elenco non propone (procedure ante 2024 in
 *   archivio, voci non più di pertinenza) restano visibili e spuntate: senza, il salvataggio
 *   del modulo toglieva il collegamento.
 */
class ObbligoWidget implements TrustedCallbackInterface {

  const CAMPO = 'field_obbligo_di_pubblicazione';

  const GRUPPO = 'group_amministrazione_trasparent';

  /**
   * Voci escluse da keryx che si collegano a mano ai documenti.
   *
   * 9485 Provvedimenti dirigenti amministrativi (accordi, art. 23, c. 1, lett. d), 9560 RPCT
   * (whistleblowing), 9578 Progetti di investimento pubblico (elenchi annuali), 9580 Documenti
   * di gara (delibera ANAC 264/2023, all. 1, riga 13). Restano escluse quelle assolte da un
   * collegamento o da una vista (9401, 9445, 9446, 9447, 9463, 9465, 9559, 9562).
   */
  const SELEZIONABILI = [9485, 9560, 9578, 9580];

  /**
   * Obblighi già collegati al documento del modulo in corso.
   *
   * La validazione del riferimento (ValidReference) rifiuta le voci che l'elenco non propone,
   * anche se già collegate: senza, un documento delle procedure ante 2024 (voci in archivio)
   * non si potrebbe più salvare dal modulo. Per il documento del modulo sono valide anche le
   * voci che ha già (queryAlter()); non sono proposte per gli altri documenti.
   *
   * @var int[]
   */
  protected static array $collegati = [];

  /**
   * Fase delle voci con lo stesso nome (delibera ANAC 264/2023, all. 1).
   */
  const FASI = [
    9582 => 'fase di affidamento',
    9585 => 'fase esecutiva',
  ];

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['preRender'];
  }

  /**
   * Hook_views_pre_view(): rende selezionabili le voci di SELEZIONABILI.
   */
  public static function preView(ViewExecutable $view, string $display_id): void {
    if ($view->id() !== 'amministrazione_trasparente' || $display_id !== 'selezione_obbligo') {
      return;
    }
    $display = $view->displayHandlers->get($display_id);
    $filtri = $display->getOption('filters');
    $regex = $filtri['tid_raw']['value']['value'] ?? '';
    if (!preg_match('/^\^\((.*)\)\.\*$/', $regex, $m)) {
      return;
    }
    $voci = array_filter(explode('|', $m[1]), fn($v) => !in_array((int) rtrim($v, '$'), self::SELEZIONABILI, TRUE));
    if ($voci) {
      $filtri['tid_raw']['value']['value'] = '^(' . implode('|', $voci) . ').*';
    }
    else {
      unset($filtri['tid_raw']);
    }
    $display->setOption('filters', $filtri);
  }

  /**
   * Hook_views_query_alter(): nell'elenco anche le voci già collegate al documento del modulo.
   */
  public static function queryAlter(ViewExecutable $view, QueryPluginBase $query): void {
    if (!self::$collegati || $view->id() !== 'amministrazione_trasparente' || $view->current_display !== 'selezione_obbligo' || !$query instanceof Sql) {
      return;
    }
    // Filtri di keryx (gruppo 1) oppure voci già collegate.
    $query->setGroupOperator('OR');
    $query->addWhere('custom_config_keryx_collegati', 'taxonomy_term_field_data.tid', self::$collegati, 'IN');
  }

  /**
   * Hook_form_node_form_alter() per i documenti.
   */
  public static function alter(array &$form, FormStateInterface $form_state, NodeInterface $node): void {
    if (($form[self::CAMPO]['widget']['#type'] ?? '') !== 'checkboxes') {
      return;
    }
    $widget = &$form[self::CAMPO]['widget'];
    $collegati = array_map('intval', array_column($node->get(self::CAMPO)->getValue(), 'target_id'));
    self::$collegati = $collegati;
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');

    // Voci già collegate che l'elenco non propone: restano, spuntate.
    $default = array_map('intval', (array) ($widget['#default_value'] ?? []));
    foreach ($collegati as $tid) {
      if (!isset($widget['#options'][$tid]) && ($termine = $storage->load($tid))) {
        $widget['#options'][$tid] = '<strong>' . Html::escape($termine->label()) . '</strong> <em>'
          . t('Voce collegata a questo documento, non più proposta per i nuovi documenti (procedure precedenti al 2024 o voce non di pertinenza).') . '</em>';
      }
      if (isset($widget['#options'][$tid]) && !in_array($tid, $default, TRUE)) {
        $default[] = $tid;
      }
    }
    $widget['#default_value'] = $default;

    foreach (self::FASI as $tid => $fase) {
      if (isset($widget['#options'][$tid])) {
        $widget['#options'][$tid] = preg_replace('#</strong>#', ' (' . $fase . ')</strong>', (string) $widget['#options'][$tid], 1);
      }
    }

    // Sezione di 1° livello di ogni voce, dalle pagine di Amministrazione trasparente che la
    // elencano (campo field_obblighi_di_pubblicazione), nell'ordine del menu.
    $sezioni = [];
    $rows = \Drupal::database()->query('SELECT field_obblighi_di_pubblicazione_target_id AS obbligo, entity_id AS pagina FROM {taxonomy_term__field_obblighi_di_pubblicazione} WHERE field_obblighi_di_pubblicazione_target_id IN (:tids[])', [':tids[]' => array_keys($widget['#options']) ?: [0]])->fetchAll();
    $radici = [];
    foreach ($rows as $r) {
      if (isset($radici[$r->obbligo])) {
        continue;
      }
      $catena = $storage->loadAllParents($r->pagina);
      $radice = end($catena);
      if ($radice) {
        $radici[$r->obbligo] = $radice;
      }
    }
    foreach (array_keys($widget['#options']) as $tid) {
      $radice = $radici[$tid] ?? NULL;
      $chiave = $radice ? (int) $radice->id() : 0;
      $sezioni[$chiave] ??= [
        'titolo' => $radice ? $radice->label() : (string) t('Altre voci'),
        'peso' => $radice ? (int) $radice->getWeight() : PHP_INT_MAX,
        'voci' => [],
      ];
      $sezioni[$chiave]['voci'][] = $tid;
    }
    uasort($sezioni, fn($a, $b) => [$a['peso'], $a['titolo']] <=> [$b['peso'], $b['titolo']]);
    $widget['#custom_config_keryx_sezioni'] = $sezioni;
    $widget['#pre_render'][] = [self::class, 'preRender'];

    // Riquadro aperto solo se il documento ha già un obbligo; nel titolo le voci scelte. I gruppi
    // di field_group si aggiungono in un hook_form_alter che può girare dopo questo: si
    // modificano in un #process, prima che field_group costruisca i riquadri.
    $titolo = (string) t('Amministrazione trasparente');
    if ($default) {
      $nomi = [];
      foreach ($default as $tid) {
        $termine = $storage->load($tid);
        if ($termine) {
          $nomi[] = $termine->label() . (isset(self::FASI[$tid]) ? ' (' . self::FASI[$tid] . ')' : '');
        }
      }
      $altri = count($nomi) - 2;
      $titolo .= ': ' . implode(', ', array_slice($nomi, 0, 2)) . ($altri > 0 ? ' ' . t('e altre @n', ['@n' => $altri]) : '');
    }
    $form['#custom_config_keryx_gruppo'] = ['titolo' => $titolo, 'aperto' => !empty($default)];
    array_unshift($form['#process'], [self::class, 'processGruppo']);
  }

  /**
   * #process del form: titolo e apertura del riquadro "Amministrazione trasparente".
   */
  public static function processGruppo(array $form, FormStateInterface $form_state): array {
    if (isset($form['#fieldgroups'][self::GRUPPO], $form['#custom_config_keryx_gruppo'])) {
      $gruppo = $form['#fieldgroups'][self::GRUPPO];
      $gruppo->label = $form['#custom_config_keryx_gruppo']['titolo'];
      $gruppo->format_settings['open'] = $form['#custom_config_keryx_gruppo']['aperto'];
    }
    return $form;
  }

  /**
   * Raggruppa le caselle per sezione in riquadri richiudibili (solo presentazione).
   */
  public static function preRender(array $element): array {
    $peso = 0;
    foreach ($element['#custom_config_keryx_sezioni'] ?? [] as $chiave => $sezione) {
      $scelte = 0;
      $gruppo = [];
      foreach ($sezione['voci'] as $tid) {
        if (!isset($element[$tid])) {
          continue;
        }
        if (!empty($element[$tid]['#value'])) {
          $scelte++;
        }
        $gruppo[$tid] = $element[$tid];
        unset($element[$tid]);
      }
      if (!$gruppo) {
        continue;
      }
      $element['custom_config_keryx_sezione_' . $chiave] = [
        '#type' => 'details',
        '#title' => $sezione['titolo'] . ($scelte ? ' (' . \Drupal::translation()->formatPlural($scelte, '1 voce scelta', '@count voci scelte') . ')' : ''),
        '#open' => $scelte > 0,
        '#weight' => $peso++,
        '#attributes' => ['class' => ['custom-config-keryx-obbligo-sezione']],
      ] + $gruppo;
    }
    return $element;
  }

}
