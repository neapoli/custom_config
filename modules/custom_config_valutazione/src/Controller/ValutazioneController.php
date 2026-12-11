<?php

namespace Drupal\custom_config_valutazione\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\custom_config_valutazione\Valutazione;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Riceve la valutazione di una pagina (POST, anche senza JavaScript).
 */
class ValutazioneController extends ControllerBase {

  /**
   * Invii consentiti allo stesso indirizzo in un'ora, su tutto il sito.
   */
  const LIMITE_ORA = 20;

  /**
   * Registra la valutazione e risponde in JSON (JavaScript) o torna alla pagina.
   */
  public function invia(Request $request) {
    $json = $request->isXmlHttpRequest() || str_contains((string) $request->headers->get('Accept'), 'application/json');
    $tipo = (string) $request->request->get('entity_type');
    $id = (int) $request->request->get('entity_id');
    $voto = (int) $request->request->get('voto');
    $motivi = $request->request->all()['motivi'] ?? [];
    $motivi = is_array($motivi) ? array_values(array_unique(array_map('strval', $motivi))) : [];

    $entita = in_array($tipo, ['node', 'taxonomy_term'], TRUE) && $id > 0
      ? $this->entityTypeManager()->getStorage($tipo)->load($id)
      : NULL;
    $esito = 'errore';
    if ($entita && Valutazione::valutabile($entita) && $voto >= 1 && $voto <= 5) {
      $flood = \Drupal::flood();
      $pagina = 'custom_config_valutazione.' . $tipo . '.' . $id;
      if ((string) $request->request->get('sito_web') !== '') {
        // Programma automatico: si risponde come se fosse andata bene, senza registrare.
        $esito = 'ok';
      }
      elseif (!$flood->isAllowed('custom_config_valutazione', self::LIMITE_ORA, 3600) || !$flood->isAllowed($pagina, 1, 86400)) {
        $esito = 'limite';
      }
      else {
        Valutazione::salva($entita, $voto, array_values(array_intersect($motivi, Valutazione::motiviAmmessi($voto))));
        $flood->register('custom_config_valutazione', 3600);
        $flood->register($pagina, 86400);
        $esito = 'ok';
      }
    }

    if ($json) {
      return new JsonResponse(['esito' => $esito], $esito === 'errore' ? 400 : 200);
    }
    $messaggi = [
      'ok' => 'Grazie per il tuo aiuto!',
      'limite' => 'Hai già valutato questa pagina: grazie!',
      'errore' => 'Non è stato possibile registrare la valutazione.',
    ];
    $this->messenger()->addStatus($messaggi[$esito]);
    $url = $entita ? $entita->toUrl()->toString() : '/';
    return new RedirectResponse($url . '#ccv-titolo', 303);
  }

}
