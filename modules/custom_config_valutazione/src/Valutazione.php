<?php

namespace Drupal\custom_config_valutazione;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Valutazione delle pagine da parte degli utenti (D.Lgs. 82/2005, art. 7, c. 3).
 *
 * "Per i servizi in rete, i soggetti di cui all'articolo 2, comma 2, consentono agli
 * utenti di esprimere la soddisfazione rispetto alla qualità, anche in termini di
 * fruibilità, accessibilità e tempestività, del servizio reso all'utente stesso e
 * pubblicano sui propri siti i dati risultanti, ivi incluse le statistiche di utilizzo."
 *
 * Riquadro del modello dei siti di Designers Italia ("Quanto sono chiare le informazioni
 * su questa pagina?"): da 1 a 5 stelle e i motivi, senza testo libero. Si registrano solo
 * pagina, voto, motivi e data: niente IP, utente o cookie. Il limite agli invii usa il
 * servizio flood di Drupal, che conserva l'indirizzo IP solo per la durata della finestra.
 */
class Valutazione {

  /**
   * Tag di cache dei risultati, invalidato a ogni nuova valutazione.
   */
  const TAG = 'custom_config_valutazione:risultati';

  /**
   * Motivi: codice => testo. Positivi per 4 e 5 stelle, negativi per 1-3.
   */
  const POSITIVI = [
    'p_chiare' => 'Le indicazioni erano chiare',
    'p_complete' => 'Le indicazioni erano complete',
    'p_trovato' => 'Ho trovato facilmente quello che cercavo',
    'p_tecnico' => 'Non ho avuto problemi tecnici',
    'p_altro' => 'Altro',
  ];
  const NEGATIVI = [
    'n_chiare' => 'A volte le indicazioni non erano chiare',
    'n_complete' => 'A volte le indicazioni non erano complete',
    'n_trovato' => 'Non ho trovato quello che cercavo',
    'n_tecnico' => 'Ho avuto problemi tecnici',
    'n_altro' => 'Altro',
  ];

  /**
   * Vocabolari di Amministrazione Trasparente le cui pagine si possono valutare.
   */
  const VOCABOLARI = ['amministrazione_trasparente', 'obblighi_di_pubblicazione'];

  /**
   * Pagina valutabile: nodo o termine di Amministrazione Trasparente, pubblicato.
   */
  public static function valutabile(?ContentEntityInterface $entita): bool {
    if (!$entita || ($entita instanceof EntityPublishedInterface && !$entita->isPublished())) {
      return FALSE;
    }
    return $entita->getEntityTypeId() === 'node'
      || ($entita->getEntityTypeId() === 'taxonomy_term' && in_array($entita->bundle(), self::VOCABOLARI, TRUE));
  }

  /**
   * Riquadro di valutazione per la pagina di un'entità.
   */
  public static function riquadro(ContentEntityInterface $entita): array {
    $e = fn($s) => Html::escape((string) $s);
    $azione = Url::fromRoute('custom_config_valutazione.invia')->toString();
    $stelle = '';
    for ($v = 5; $v >= 1; $v--) {
      $id = 'ccv-stella-' . $v;
      $stelle .= '<input type="radio" id="' . $id . '" name="voto" value="' . $v . '" required>'
        . '<label for="' . $id . '"><span class="visually-hidden">Valuta ' . $v . ($v === 1 ? ' stella' : ' stelle') . ' su 5</span></label>';
    }
    $motivi = function (array $voci, string $polarita, string $domanda) use ($e) {
      $html = '<fieldset class="ccv-motivi mt-3" data-polarita="' . $polarita . '"><legend class="h6">' . $e($domanda) . '</legend>';
      foreach ($voci as $codice => $testo) {
        $html .= '<div class="form-check"><input class="form-check-input" type="checkbox" id="ccv-' . $codice . '" name="motivi[]" value="' . $codice . '">'
          . '<label class="form-check-label" for="ccv-' . $codice . '">' . $e($testo) . '</label></div>';
      }
      return $html . '</fieldset>';
    };
    $markup = '<section class="custom-config-valutazione container my-5" aria-labelledby="ccv-titolo">'
      . '<div class="ccv-riquadro p-4 shadow-sm rounded">'
      . '<h2 id="ccv-titolo" class="h5">Quanto sono chiare le informazioni su questa pagina?</h2>'
      . '<form method="post" action="' . $e($azione) . '" class="ccv-form">'
      . '<input type="hidden" name="entity_type" value="' . $e($entita->getEntityTypeId()) . '">'
      . '<input type="hidden" name="entity_id" value="' . (int) $entita->id() . '">'
      // Campo trappola per i programmi automatici: le persone non lo vedono.
      . '<div class="ccv-nascosto" aria-hidden="true"><label for="ccv-sito">Lasciare vuoto</label><input type="text" id="ccv-sito" name="sito_web" tabindex="-1" autocomplete="off"></div>'
      . '<div><fieldset class="ccv-stelle"><legend class="visually-hidden">Valuta da 1 a 5 stelle la chiarezza delle informazioni su questa pagina</legend>' . $stelle . '</fieldset></div>'
      . $motivi(self::POSITIVI, 'positiva', 'Quali sono stati gli aspetti che hai preferito?')
      . $motivi(self::NEGATIVI, 'negativa', 'Dove hai incontrato le maggiori difficoltà?')
      . '<div class="mt-3"><button type="submit" class="btn btn-primary btn-sm">Invia la valutazione</button></div>'
      . '<p class="small text-secondary mt-3 mb-0">La valutazione è anonima: si registrano solo la pagina, il voto, i motivi scelti e la data. I risultati sono pubblicati in Amministrazione Trasparente, «Servizi in rete» (D.Lgs. 82/2005, art. 7, c. 3).</p>'
      . '</form>'
      . '<p class="ccv-grazie h6 mb-0" role="status" hidden>Grazie per il tuo aiuto!</p>'
      . '</div></section>';
    // Markup già sicuro (valori con escape): il filtro di #markup toglierebbe form e input.
    return [
      '#markup' => Markup::create($markup),
      '#attached' => ['library' => ['custom_config_valutazione/valutazione']],
      '#weight' => 1000,
    ];
  }

  /**
   * Registra una valutazione già validata.
   */
  public static function salva(ContentEntityInterface $entita, int $voto, array $motivi): void {
    \Drupal::database()->insert('custom_config_valutazione')->fields([
      'entity_type' => $entita->getEntityTypeId(),
      'entity_id' => (int) $entita->id(),
      'bundle' => $entita->bundle(),
      'voto' => $voto,
      'motivi' => implode(',', $motivi),
      'created' => \Drupal::time()->getRequestTime(),
    ])->execute();
    Cache::invalidateTags([self::TAG]);
  }

  /**
   * Motivi ammessi per un voto.
   *
   * @return string[]
   */
  public static function motiviAmmessi(int $voto): array {
    return array_keys($voto >= 4 ? self::POSITIVI : self::NEGATIVI);
  }

  /**
   * Sintesi di una pagina: [numero, media] dal 1° gennaio di cinque anni fa.
   */
  public static function sintesi(string $tipo, int $id): array {
    $q = \Drupal::database()->select('custom_config_valutazione', 'v')
      ->condition('entity_type', $tipo)
      ->condition('entity_id', $id)
      ->condition('created', self::inizio(), '>=');
    $q->addExpression('COUNT(*)', 'n');
    $q->addExpression('AVG(voto)', 'media');
    $r = $q->execute()->fetchAssoc();
    return [(int) ($r['n'] ?? 0), $r['media'] !== NULL ? (float) $r['media'] : NULL];
  }

  /**
   * Risultati di tutto il sito, per anno, in HTML (sezione "Servizi in rete").
   */
  public static function risultati(): array {
    $cache = (new CacheableMetadata())->addCacheTags([self::TAG]);
    $db = \Drupal::database();
    $righe = $db->query('SELECT FROM_UNIXTIME(created, :f) AS anno, voto, motivi FROM {custom_config_valutazione} WHERE created >= :da', [':f' => '%Y', ':da' => self::inizio()])->fetchAll();
    $attivazione = (int) \Drupal::state()->get('custom_config_valutazione.attivazione', 0);
    $dal = $attivazione ? \Drupal::service('date.formatter')->format($attivazione, 'custom', 'd/m/Y') : '';
    if (!$righe) {
      $build = ['#markup' => '<p>La rilevazione della soddisfazione degli utenti è attiva in tutte le pagine di contenuto del sito' . ($dal ? ' dal ' . $dal : '') . ' («Quanto sono chiare le informazioni su questa pagina?»): non sono ancora state raccolte valutazioni.</p>'];
      $cache->applyTo($build);
      return $build;
    }
    $anni = [];
    $motivi = [];
    foreach ($righe as $r) {
      $anni[$r->anno][(int) $r->voto] = ($anni[$r->anno][(int) $r->voto] ?? 0) + 1;
      foreach (array_filter(explode(',', $r->motivi)) as $m) {
        $motivi[$r->anno][$m] = ($motivi[$r->anno][$m] ?? 0) + 1;
      }
    }
    krsort($anni);
    $etichette = self::POSITIVI + self::NEGATIVI;
    $num = fn($x, $d = 0) => number_format($x, $d, ',', '.');
    $tabella = '';
    foreach ($anni as $anno => $voti) {
      $n = array_sum($voti);
      $media = array_sum(array_map(fn($v, $c) => $v * $c, array_keys($voti), $voti)) / $n;
      // Una riga per voto, dal più alto: etichetta, barra proporzionale, numero e percentuale.
      $distr = '';
      for ($v = 5; $v >= 1; $v--) {
        $c = $voti[$v] ?? 0;
        $perc = 100 * $c / $n;
        $distr .= '<div class="ccv-distr-riga"><span class="ccv-distr-voto">' . $v . ($v === 1 ? ' stella' : ' stelle') . '</span>'
          . '<span class="ccv-distr-barra" aria-hidden="true"><span style="width:' . round($perc) . '%"></span></span>'
          . '<span class="ccv-distr-num">' . $num($c) . ' (' . $num($perc) . '%)</span></div>';
      }
      $top = $motivi[$anno] ?? [];
      arsort($top);
      $top = array_slice($top, 0, 3, TRUE);
      $tabella .= '<tr><th scope="row">' . Html::escape($anno) . '</th><td class="text-center">' . $num($n) . '</td><td class="text-center">' . $num($media, 2) . '</td><td class="ccv-distr">' . $distr . '</td><td>'
        . implode('<br>', array_map(fn($m, $c) => Html::escape(($m[0] === 'p' ? '+ ' : '− ') . ($etichette[$m] ?? $m)) . ' (' . $num($c) . ')', array_keys($top), $top)) . '</td></tr>';
    }
    $markup = '<p>Risultati della rilevazione della soddisfazione degli utenti, attiva in tutte le pagine di contenuto del sito' . ($dal ? ' dal ' . $dal : '') . ' («Quanto sono chiare le informazioni su questa pagina?», da 1 a 5 stelle).</p>'
      . '<div class="table-responsive"><table class="table table-striped"><caption>Valutazioni degli utenti per anno</caption><thead><tr>'
      . '<th scope="col">Anno</th><th scope="col" class="text-center">Valutazioni</th><th scope="col" class="text-center">Media (da 1 a 5)</th><th scope="col">Distribuzione dei voti</th><th scope="col">Motivi più indicati</th>'
      . '</tr></thead><tbody>' . $tabella . '</tbody></table></div>';
    $build = [
      '#markup' => Markup::create($markup),
      '#attached' => ['library' => ['custom_config_valutazione/valutazione']],
    ];
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Inizio del periodo pubblicato: 1° gennaio di quattro anni prima dell'anno in corso.
   */
  protected static function inizio(): int {
    return mktime(0, 0, 0, 1, 1, (int) date('Y') - 4);
  }

}
