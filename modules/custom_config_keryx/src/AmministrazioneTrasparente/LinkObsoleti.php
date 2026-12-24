<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Collegamenti esterni non più raggiungibili nei template delle voci di AT.
 *
 * Il template del tema skenografia per le voci "non di pertinenza" rinvia al
 * D.Lgs. 97/2016 con una pagina della Funzione pubblica che non esiste più
 * (404). Senza modificare il tema, il collegamento si sostituisce nella pagina
 * della voce con il testo del decreto su Normattiva.
 */
class LinkObsoleti implements TrustedCallbackInterface {

  /**
   * Collegamenti da sostituire: vecchio indirizzo => [nuovo indirizzo, title].
   */
  const SOSTITUZIONI = [
    'https://www.funzionepubblica.gov.it/articolo/ministro/12-02-2016/trasparenza' => [
      'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:decreto.legislativo:2016-05-25;97',
      'Leggi il D.lgs. 97/2016 su Normattiva in una nuova finestra',
    ],
  ];

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['postRender'];
  }

  /**
   * #post_render della voce: sostituisce i collegamenti obsoleti.
   */
  public static function postRender($markup, array $element) {
    $testo = (string) $markup;
    foreach (self::SOSTITUZIONI as $vecchio => [$nuovo, $title]) {
      if (strpos($testo, $vecchio) === FALSE) {
        continue;
      }
      $testo = preg_replace(
        '/href="' . preg_quote($vecchio, '/') . '"(\s+title=")[^"]*"/',
        'href="' . htmlspecialchars($nuovo, ENT_QUOTES, 'UTF-8') . '"${1}' . $title . '"',
        $testo
      );
      $testo = str_replace($vecchio, htmlspecialchars($nuovo, ENT_QUOTES, 'UTF-8'), $testo);
    }
    return \Drupal\Core\Render\Markup::create($testo);
  }

}
