<?php

namespace Drupal\custom_config_keryx\Controller;

use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Articolazione;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Dati strutturati di Amministrazione Trasparente in formato aperto.
 *
 * Art. 13 D.Lgs. 33/2013 (Organizzazione > Articolazione degli uffici):
 * CSV e JSON conforme allo schema ANAC art.13-v1.0, generati al momento dalle
 * strutture organizzative del sito (vedi Articolazione).
 */
class DatiStrutturatiController extends ControllerBase {

  /**
   * Restituisce i dati dell'art. 13 nel formato richiesto.
   */
  public function art13(string $formato): CacheableResponse {
    $dati = Articolazione::dati();
    if ($formato === 'csv') {
      $response = new CacheableResponse(Articolazione::csv($dati), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="articolazione-uffici-art13.csv"',
      ]);
    }
    elseif ($formato === 'json-anac') {
      $json = json_encode(Articolazione::json($dati), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      $response = new CacheableResponse($json, 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'inline; filename="articolazione-uffici-art13.json"',
      ]);
    }
    else {
      throw new NotFoundHttpException();
    }
    $response->addCacheableDependency($dati['cache']);
    return $response;
  }

}
