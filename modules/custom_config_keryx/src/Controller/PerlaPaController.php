<?php

namespace Drupal\custom_config_keryx\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\PerlaPa;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Download delle attestazioni PerlaPA di un anno in un unico ZIP.
 *
 * Per l'archivio della segreteria o per i revisori: i PDF delle attestazioni
 * di insussistenza di conflitti di interesse (D.Lgs. 165/2001, art. 53,
 * c. 14) dei documenti pubblicati, con l'elenco in CSV.
 */
class PerlaPaController extends ControllerBase {

  /**
   * ZIP delle attestazioni di un anno di conferimento.
   */
  public function zip(int $anno): BinaryFileResponse {
    $percorso = PerlaPa::zip($anno);
    if (!$percorso) {
      throw new NotFoundHttpException();
    }
    $risposta = new BinaryFileResponse($percorso, 200, [
      'Content-Type' => 'application/zip',
      'Cache-Control' => 'private, no-store',
    ], FALSE);
    $risposta->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'attestazioni-perlapa-' . $anno . '.zip');
    $risposta->deleteFileAfterSend(TRUE);
    return $risposta;
  }

}
