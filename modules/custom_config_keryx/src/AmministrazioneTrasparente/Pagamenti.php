<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\keryx\Helper\Helper;

/**
 * IBAN e pagamenti informatici (obbligo 9542; D.Lgs. 33/2013, art. 36).
 *
 * Art. 36: le amministrazioni pubblicano e specificano nelle richieste di pagamento i dati
 * dell'art. 5 del D.Lgs. 82/2005 (CAD): i pagamenti si eseguono tramite la piattaforma
 * pagoPA. Per le scuole i pagamenti dell'utenza passano da Pago in Rete del Ministero (l'Istituto
 * vi aderisce dal 1° luglio 2020); l'obbligo di integrare i sistemi di incasso con pagoPA decorre
 * dal 28/02/2021 (D.Lgs. 217/2017, art. 65, c. 2, come modificato dal D.L. 76/2020). Con pagoPA
 * obbligatorio non si pubblica l'IBAN.
 *
 * Si aggiungono i dati per la fatturazione elettronica (D.M. 55/2013), dalla sede legale
 * dei luoghi di keryx: denominazione, indirizzo, codici fiscale, meccanografico, IPA e
 * univoco ufficio, e-mail (PEO) e PEC.
 */
class Pagamenti {

  /**
   * Obbligo keryx.
   */
  const IBAN = 9542;

  /**
   * Collegamenti a Pago in Rete: indirizzo => testo.
   */
  const PAGO_IN_RETE = [
    'https://www.istruzione.it/pagoinrete/' => 'Pago in Rete',
    'https://www.istruzione.it/pagoinrete/accedere.html' => 'Come accedere',
    'https://www.istruzione.it/pagoinrete/come.html' => 'Come pagare',
    'https://www.istruzione.it/pagoinrete/istituti.html' => 'Prestatori del servizio',
    'https://www.istruzione.it/pagoinrete/assistenza.html' => 'Assistenza',
  ];

  /**
   * Dati della sede legale: luogo con "Sede legale" e codici di keryx.
   *
   * @return array
   *   Etichetta => valore (solo i dati presenti).
   */
  public static function datiFatturazione(): array {
    $codici = Helper::getDatiSedeLegale();
    $dati = ['Denominazione' => (string) \Drupal::config('system.site')->get('name')];
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'luogo')
      ->condition('status', 1)
      ->condition('field_sede_legale', 1)
      ->range(0, 1)
      ->execute();
    $sede = $ids ? $storage->load(reset($ids)) : NULL;
    if ($sede && !$sede->get('field_indirizzo')->isEmpty()) {
      $a = $sede->get('field_indirizzo')->first()->getValue();
      $localita = trim(($a['postal_code'] ?? '') . ' ' . ($a['locality'] ?? ''));
      if (!empty($a['administrative_area'])) {
        $localita .= ' (' . $a['administrative_area'] . ')';
      }
      $dati['Indirizzo'] = implode(', ', array_filter([trim($a['address_line1'] ?? ''), $localita], 'strlen'));
    }
    $dati += [
      'Codice fiscale' => $codici['codice_fiscale'] ?? '',
      'Codice meccanografico' => $codici['codice_meccanografico'] ?? '',
      'Codice IPA' => $codici['codice_ipa'] ?? '',
      'Codice univoco ufficio per la fatturazione elettronica' => $codici['codice_cuf'] ?? '',
    ];
    if ($sede && $sede->hasField('field_email') && !$sede->get('field_email')->isEmpty()) {
      $dati['E-mail (PEO)'] = mb_strtolower(trim((string) $sede->get('field_email')->value));
    }
    if ($sede && $sede->hasField('field_pec') && !$sede->get('field_pec')->isEmpty()) {
      $dati['PEC'] = mb_strtolower(trim((string) $sede->get('field_pec')->value));
    }
    return array_filter(array_map('trim', $dati), 'strlen');
  }

  /**
   * Riquadro della pagina 9542.
   */
  public static function build(): array {
    $e = fn($s) => Html::escape((string) $s);
    $pulsanti = '';
    foreach (self::PAGO_IN_RETE as $url => $testo) {
      $pulsanti .= '<a class="btn btn-xs btn-primary me-2 my-2" href="' . $e($url) . '" target="_blank" title="' . $e($testo . ' - Pago in Rete, Ministero dell\'istruzione e del merito (nuova finestra)') . '">' . $e($testo) . '</a>';
    }
    $righe = '';
    foreach (self::datiFatturazione() as $etichetta => $valore) {
      $righe .= '<tr><th scope="row">' . $e($etichetta) . '</th><td>' . $e($valore) . '</td></tr>';
    }
    $html = '<div class="p-5 border w-75">'
      . '<h2 class="h5">Pagamenti a favore dell\'Istituto</h2>'
      . '<p>Dal 1° luglio 2020 l\'Istituto accetta i pagamenti dovuti dalle famiglie e dagli altri utenti solo tramite la piattaforma pagoPA, con il servizio Pago in Rete del Ministero dell\'istruzione e del merito: per questo non si pubblica un IBAN per i versamenti (D.Lgs. 33/2013, art. 36; D.Lgs. 82/2005, art. 5, c. 1; D.Lgs. 217/2017, art. 65, c. 2, come modificato dal D.L. 76/2020).</p>'
      . '<p class="mb-4">' . $pulsanti . '</p>'
      . '<h2 class="h5">Dati per la fatturazione elettronica</h2>'
      . '<p>Dati da indicare nelle fatture elettroniche intestate all\'Istituto (D.M. 55/2013).</p>'
      . '<div class="table-responsive"><table class="table table-sm mb-0"><caption class="visually-hidden">Dati per la fatturazione elettronica</caption><tbody>' . $righe . '</tbody></table></div>'
      . '</div>';
    return [
      '#markup' => Markup::create($html),
      '#weight' => 100,
      '#cache' => ['tags' => ['node_list:luogo', 'config:system.site']],
    ];
  }

}
