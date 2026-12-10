<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;

/**
 * Bandi di gara e contratti > Progetti di investimento pubblico.
 *
 * L. 3/2003, art. 11, c. 2-quater (introdotto dal D.L. 76/2020, art. 41, c. 1): "I
 * soggetti titolari di progetti d'investimento pubblico danno notizia, con periodicità
 * annuale, in apposita sezione dei propri siti web istituzionali, dell'elenco dei
 * progetti finanziati, indicandone il CUP, l'importo totale del finanziamento, le fonti
 * finanziarie, la data di avvio del progetto e lo stato di attuazione finanziario e
 * procedurale" (allegato 1 alla delibera ANAC 264/2023, mod. 601/2023).
 *
 * L'elenco si ricava dai contenuti "finanziamento" pubblicati con il CUP. Lo stato
 * finanziario viene dal riquadro "Stato di attuazione" della descrizione del progetto
 * (pagamenti), che per i programmi di coesione scrive lo script OpenCoesione del kit;
 * se manca, si rinvia alla scheda del progetto.
 */
class ProgettiInvestimento {

  /**
   * Obbligo keryx "Progetti di investimento pubblico".
   */
  const OBBLIGO = 9578;

  /**
   * Render array con la tabella dei progetti.
   */
  public static function build(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $cache = (new CacheableMetadata())->addCacheTags(['node_list:finanziamento']);
    $e = fn($s) => Html::escape((string) $s);

    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'finanziamento')
      ->condition('status', NodeInterface::PUBLISHED)
      ->exists('field_codice_cup')
      ->execute();
    $progetti = $storage->loadMultiple($ids);
    // Dal più recente per data di avvio.
    uasort($progetti, fn(NodeInterface $a, NodeInterface $b) => [(string) $b->get('field_data_inizio')->value, $b->label()] <=> [(string) $a->get('field_data_inizio')->value, $a->label()]);

    $righe = '';
    $aggiornato = 0;
    $totale = 0.0;
    foreach ($progetti as $nodo) {
      $aggiornato = max($aggiornato, (int) $nodo->getChangedTime());
      $importo = $nodo->get('field_importo_finanziamento')->value;
      $totale += (float) $importo;
      $avvio = (string) $nodo->get('field_data_inizio')->value;
      $avvio = $avvio ? \Drupal::service('date.formatter')->format(strtotime(substr($avvio, 0, 10) . ' 12:00:00'), 'custom', 'd/m/Y') : '';
      $url = $nodo->toUrl()->toString();
      $righe .= '<tr>'
        . '<td>' . $e($nodo->get('field_codice_cup')->value) . '</td>'
        . '<td><a href="' . $e($url) . '">' . $e($nodo->label()) . '</a></td>'
        . '<td>' . $e($nodo->get('field_tipologia_finanziamento')->entity?->label()) . '</td>'
        . '<td class="text-end">' . ($importo !== NULL && $importo !== '' ? '€ ' . number_format((float) $importo, 2, ',', '.') : '') . '</td>'
        . '<td>' . $e($avvio) . '</td>'
        . '<td>' . $e($nodo->get('field_stato_progetto')->entity?->label()) . '</td>'
        . '<td>' . self::statoFinanziario((string) $nodo->get('body')->value, $url) . '</td>'
        . '</tr>';
    }

    if (!$righe) {
      $markup = '<p>' . t('Nessun progetto finanziato con CUP pubblicato.') . '</p>';
    }
    else {
      $markup = '<p>Elenco dei progetti di investimento pubblico di cui l\'Istituto è titolare, con CUP, importo totale del finanziamento, fonte finanziaria, data di avvio e stato di attuazione finanziario e procedurale (L. 3/2003, art. 11, c. 2-quater). '
        . 'Elenco aggiornato al ' . \Drupal::service('date.formatter')->format($aggiornato, 'custom', 'd/m/Y') . '.</p>'
        . '<p><strong>' . count($progetti) . ' progetti finanziati per un totale di € ' . number_format($totale, 2, ',', '.') . '</strong></p>'
        . '<div class="table-responsive"><table class="table table-striped"><caption>Progetti di investimento pubblico</caption><thead><tr>'
        . '<th scope="col">CUP</th><th scope="col">Progetto</th><th scope="col">Fonte finanziaria</th><th scope="col">Importo del finanziamento</th><th scope="col">Data di avvio</th><th scope="col">Stato procedurale</th><th scope="col">Stato finanziario</th>'
        . '</tr></thead><tbody>' . $righe . '</tbody></table></div>';
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-xxl', 'py-4', 'custom-config-keryx-progetti-investimento']],
      'titolo' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => t('Elenco dei progetti finanziati'),
        '#attributes' => ['class' => ['h4', 'fw-lighter']],
      ],
      'tabella' => ['#markup' => $markup],
      '#weight' => 80,
    ];
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Pagamenti dal riquadro "Stato di attuazione" della descrizione, o rinvio alla scheda.
   */
  protected static function statoFinanziario(string $corpo, string $url): string {
    if (preg_match('#<li>\s*Pagamenti:\s*(.*?)</li>#su', $corpo, $p)) {
      $testo = 'Pagamenti: ' . trim(strip_tags($p[1]));
      if (preg_match('#aggiornati al\s+(\d{2}/\d{2}/\d{4})#u', $corpo, $d)) {
        $testo .= ' (dati al ' . $d[1] . ')';
      }
      return Html::escape($testo);
    }
    return '<a href="' . Html::escape($url) . '">Vedi la scheda del progetto</a>';
  }

}
