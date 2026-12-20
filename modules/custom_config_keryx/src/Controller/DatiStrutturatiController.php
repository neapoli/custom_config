<?php

namespace Drupal\custom_config_keryx\Controller;

use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Articolazione;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\AttiGenerali;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Bilanci;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Premi;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Procedimenti;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\ProvvedimentiSemestrali;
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
      $json = \Drupal\custom_config_keryx\AmministrazioneTrasparente\Json::encode(Articolazione::json($dati), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

  /**
   * Atti amministrativi generali (art. 12, c. 1) in CSV o XLSX.
   */
  public function art12(string $formato): CacheableResponse {
    $dati = AttiGenerali::dati();
    if ($formato === 'csv') {
      $response = new CacheableResponse(AttiGenerali::csv($dati['righe']), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="atti-amministrativi-generali-art12.csv"',
      ]);
    }
    elseif ($formato === 'xlsx' && ($xlsx = AttiGenerali::xlsx($dati['righe'])) !== NULL) {
      $response = new CacheableResponse($xlsx, 200, [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition' => 'attachment; filename="atti-amministrativi-generali-art12.xlsx"',
      ]);
    }
    else {
      throw new NotFoundHttpException();
    }
    $response->addCacheableDependency($dati['cache']);
    return $response;
  }

  /**
   * Premi collegati alla performance (art. 20) in CSV o JSON.
   */
  public function premi(string $formato): CacheableResponse {
    if ($formato === 'csv') {
      $response = new CacheableResponse(Premi::csv(), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="premi-art20.csv"',
      ]);
    }
    elseif ($formato === 'json') {
      $response = new CacheableResponse(\Drupal\custom_config_keryx\AmministrazioneTrasparente\Json::encode(Premi::esporta(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'inline; filename="premi-art20.json"',
      ]);
    }
    else {
      throw new NotFoundHttpException();
    }
    $response->addCacheableDependency(Premi::cacheEsportazione());
    return $response;
  }

  /**
   * Tipologie di procedimento (art. 35) in CSV.
   */
  /**
   * Provvedimenti dei dirigenti (art. 23, c. 1, lett. b): anno e semestre dall'indirizzo.
   */
  public function art23(string $formato): CacheableResponse {
    $righe = ProvvedimentiSemestrali::righe();
    [, $anno, $semestre] = ProvvedimentiSemestrali::scelta($righe);
    $righe = ProvvedimentiSemestrali::filtra($righe, $anno, $semestre);
    $nome = 'provvedimenti-dirigenti-art23-' . $anno . ($semestre === 'tutti' ? '' : '-s' . $semestre);
    if ($formato === 'xlsx' && ($xlsx = ProvvedimentiSemestrali::xlsx($righe)) !== NULL) {
      $response = new CacheableResponse($xlsx, 200, [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition' => 'attachment; filename="' . $nome . '.xlsx"',
      ]);
    }
    elseif ($formato === 'json') {
      $response = new CacheableResponse(ProvvedimentiSemestrali::json($righe), 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="' . $nome . '.json"',
      ]);
    }
    else {
      $response = new CacheableResponse(ProvvedimentiSemestrali::csv($righe), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="' . $nome . '.csv"',
      ]);
    }
    $response->getCacheableMetadata()->addCacheTags(['node_list:documento'])->addCacheContexts(['url.query_args:anno', 'url.query_args:semestre']);
    return $response;
  }

  /**
   * Relazioni degli organi di revisione (art. 31, schema ANAC) in CSV o JSON.
   */
  public function art31(string $formato): CacheableResponse {
    $classe = \Drupal\custom_config_keryx\AmministrazioneTrasparente\OrganiRevisione::class;
    if ($formato === 'json') {
      $response = new CacheableResponse(\Drupal\custom_config_keryx\AmministrazioneTrasparente\Json::encode($classe::esporta(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'inline; filename="organi-di-revisione-art31.json"',
      ]);
    }
    else {
      $response = new CacheableResponse($classe::csv(), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="organi-di-revisione-art31.csv"',
      ]);
    }
    $response->getCacheableMetadata()->addCacheTags(['node_list:documento']);
    return $response;
  }

  /**
   * Registro degli accessi (delibera ANAC 1309/2016) in CSV, XLSX o JSON.
   */
  public function accessi(string $formato): CacheableResponse {
    $classe = \Drupal\custom_config_keryx\AmministrazioneTrasparente\RegistroAccessi::class;
    if ($formato === 'json') {
      $response = new CacheableResponse(\Drupal\custom_config_keryx\AmministrazioneTrasparente\Json::encode($classe::esporta(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'inline; filename="registro-degli-accessi.json"',
      ]);
    }
    elseif ($formato === 'xlsx' && ($xlsx = $classe::xlsx()) !== NULL) {
      $response = new CacheableResponse($xlsx, 200, [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition' => 'attachment; filename="registro-degli-accessi.xlsx"',
      ]);
    }
    elseif ($formato === 'csv') {
      $response = new CacheableResponse($classe::csv(), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="registro-degli-accessi.csv"',
      ]);
    }
    else {
      throw new NotFoundHttpException();
    }
    $response->getCacheableMetadata()->addCacheTags(['node_list:documento']);
    return $response;
  }

  public function procedimenti(): CacheableResponse {
    $response = new CacheableResponse(Procedimenti::csv(), 200, [
      'Content-Type' => 'text/csv; charset=UTF-8',
      'Content-Disposition' => 'attachment; filename="tipologie-di-procedimento.csv"',
    ]);
    $response->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'));
    $response->getCacheableMetadata()->addCacheTags(['node_list:struttura_organizzativa', 'node_list:persona', 'node_list:luogo', 'node_list:servizio', 'node_list:paragraph']);
    return $response;
  }


  /**
   * Bilanci (art. 29): entrate e spese di un esercizio o di tutti, in CSV o JSON.
   */
  public function bilanci(string $tipo, string $formato, string $esercizio): CacheableResponse {
    $righe = Bilanci::esporta($tipo, $esercizio);
    if ($righe === NULL) {
      throw new NotFoundHttpException();
    }
    $nome = ($tipo === 'indicatori' ? 'indicatori-bilancio-' : 'bilancio-' . $tipo . '-') . $esercizio;
    if ($formato === 'csv') {
      $response = new CacheableResponse(Bilanci::csv($righe), 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="' . $nome . '.csv"',
      ]);
    }
    else {
      $response = new CacheableResponse(\Drupal\custom_config_keryx\AmministrazioneTrasparente\Json::encode($righe, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), 200, [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Content-Disposition' => 'inline; filename="' . $nome . '.json"',
      ]);
    }
    $response->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'));
    $response->getCacheableMetadata()->setCacheMaxAge(86400);
    return $response;
  }

}
