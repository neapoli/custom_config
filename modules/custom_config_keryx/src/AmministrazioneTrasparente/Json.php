<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

/**
 * JSON dei dati in formato aperto con gli importi scritti come nel dato.
 *
 * Con serialize_precision diverso da -1 (su Ouitoulía vale 100) json_encode()
 * scrive i decimali in rappresentazione binaria completa (es. 317887.41 come
 * 317887.4099999999743886291980743408203125): qui si usa sempre -1, la
 * rappresentazione più breve che restituisce lo stesso numero.
 */
class Json {

  /**
   * Come json_encode(), con serialize_precision = -1.
   */
  public static function encode(mixed $dati, int $flags = 0): string {
    $precedente = ini_get('serialize_precision');
    ini_set('serialize_precision', '-1');
    try {
      return (string) json_encode($dati, $flags);
    }
    finally {
      ini_set('serialize_precision', (string) $precedente);
    }
  }

}
