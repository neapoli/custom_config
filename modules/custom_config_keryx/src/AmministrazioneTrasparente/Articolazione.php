<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Dati dell'art. 13 D.Lgs. 33/2013 secondo lo schema ANAC (delibera 495/2024).
 *
 * Organizzazione > Articolazione degli uffici: organi di indirizzo e di
 * amministrazione e gestione con le competenze; uffici con tipologia,
 * competenze, responsabile, qualifica e recapiti. I dati si ricavano dalle
 * strutture organizzative del sito, così pagina, CSV e JSON sono sempre
 * allineati alle schede degli uffici:
 * - organi e uffici sono scelti nelle impostazioni di keryx (se non scelti:
 *   organi collegiali "Consiglio" e "Giunta" e la dirigenza; uffici di
 *   tipologia Dirigenza scolastica e Segreteria);
 * - un ufficio sta sotto l'organo da cui dipende (campo "Dipende da"), o sotto
 *   la dirigenza;
 * - competenze: descrizione breve della struttura (sintetica, come chiede lo
 *   schema ANAC; il testo "Cosa fa" è troppo lungo per la tabella);
 * - responsabile: quello della struttura o, se manca, della struttura da cui
 *   dipende (es. le aree della segreteria -> DSGA); qualifica = ruolo;
 * - recapiti: della struttura, altrimenti della sua sede o della sede legale.
 */
class Articolazione {

  /**
   * Schema JSON ANAC dell'art. 13.
   */
  const SCHEMA = 'https://guida-servizi.anticorruzione.it/help/trasparenza/schemi/json/art.13-v1.0.schema.json';

  /**
   * Obbligo keryx "Articolazione degli uffici".
   */
  const OBBLIGO = 9444;

  /**
   * Obbligo keryx "Organigramma - Illustrazione in forma semplificata".
   */
  const OBBLIGO_ORGANIGRAMMA = 9445;

  /**
   * Chiave di stato con la data di prima pubblicazione (da non modificare).
   */
  const STATO_PRIMA_PUBBLICAZIONE = 'custom_config_keryx.art13_prima_pubblicazione';

  /**
   * Strutture organizzative selezionabili, per titolo.
   *
   * @return array
   *   nid => titolo (tipologia).
   */
  public static function opzioniStrutture(): array {
    $opzioni = [];
    $nodi = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa']);
    foreach ($nodi as $nodo) {
      $tipo = $nodo->get('field_tipologia_struttura')->entity?->label();
      $opzioni[$nodo->id()] = $nodo->label() . ($tipo ? " ($tipo)" : '');
    }
    asort($opzioni, SORT_NATURAL | SORT_FLAG_CASE);
    return $opzioni;
  }

  /**
   * Organi e uffici scelti (o predefiniti).
   *
   * @return array
   *   [organi, uffici]: due elenchi di nodi struttura_organizzativa.
   */
  public static function selezione(): array {
    $config = \Drupal::config('custom_config_keryx.settings');
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $tutte = $storage->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
    $tipo = fn(NodeInterface $n) => $n->get('field_tipologia_struttura')->entity?->label() ?? '';

    $organi = array_filter($config->get('art13_organi') ?? []);
    $uffici = array_filter($config->get('art13_uffici') ?? []);
    $organi = $organi
      ? array_intersect_key($tutte, array_flip($organi))
      : array_filter($tutte, fn($n) => $tipo($n) === 'Dirigenza scolastica' && !str_contains(mb_strtolower($n->label()), 'staff')
        || $tipo($n) === 'Organo collegiale' && preg_match('/^(consiglio di istituto|consiglio d.istituto|giunta)/i', $n->label()));
    $uffici = $uffici
      ? array_intersect_key($tutte, array_flip($uffici))
      : array_filter($tutte, fn($n) => in_array($tipo($n), ['Dirigenza scolastica', 'Segreteria'], TRUE) && !str_contains(mb_strtolower($n->label()), 'staff'));

    // Ordine degli organi: collegiali, poi dirigenza. Uffici: dirigenziali, poi per livello
    // nella catena "Dipende da" (es. DSGA prima delle aree che coordina), poi per titolo.
    $livello = function (NodeInterface $n): int {
      $l = 0;
      $visti = [];
      while (($n = $n->get('field_struttura_organizzativa')->entity) && !isset($visti[$n->id()]) && $l < 10) {
        $visti[$n->id()] = TRUE;
        $l++;
      }
      return $l;
    };
    uasort($organi, fn($a, $b) => [$tipo($a) !== 'Organo collegiale', $a->label()] <=> [$tipo($b) !== 'Organo collegiale', $b->label()]);
    uasort($uffici, fn($a, $b) => [$tipo($a) !== 'Dirigenza scolastica', $livello($a), $a->label()] <=> [$tipo($b) !== 'Dirigenza scolastica', $livello($b), $b->label()]);
    return [$organi, $uffici];
  }

  /**
   * Dati strutturati: organi con i loro uffici, e metadati di cache.
   *
   * @return array
   *   ['organi' => [...], 'ultima_modifica' => timestamp, 'cache' => CacheableMetadata].
   */
  public static function dati(): array {
    [$organi, $uffici] = self::selezione();
    $cache = (new CacheableMetadata())
      ->addCacheTags(['node_list:struttura_organizzativa', 'node_list:persona', 'node_list:luogo'])
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->addCacheableDependency(\Drupal::config('system.site'));
    $ultima = 0;
    $sedeLegale = self::sedeLegale();

    $ds = NULL;
    foreach ($organi as $organo) {
      if ($organo->get('field_tipologia_struttura')->entity?->label() === 'Dirigenza scolastica') {
        $ds = $organo->id();
        break;
      }
    }

    $righe = [];
    foreach ($organi as $organo) {
      $righe[$organo->id()] = [
        'denominazione' => $organo->label(),
        'competenze' => self::competenze($organo),
        'uffici' => [],
      ];
      $ultima = max($ultima, $organo->getChangedTime());
    }

    foreach ($uffici as $ufficio) {
      // Organo di riferimento: l'ufficio stesso, se è un organo, o il primo organo risalendo
      // la catena "Dipende da", altrimenti la dirigenza (o il primo organo).
      $padre = NULL;
      $corrente = $ufficio;
      $visti = [];
      while ($corrente && !isset($visti[$corrente->id()])) {
        $visti[$corrente->id()] = TRUE;
        if (isset($righe[$corrente->id()])) {
          $padre = $corrente->id();
          break;
        }
        $corrente = $corrente->get('field_struttura_organizzativa')->entity;
      }
      $padre = $padre ?? $ds ?? array_key_first($righe);
      if ($padre === NULL) {
        continue;
      }

      [$nominativo, $qualifica, $persona] = self::responsabile($ufficio);
      $sede = $ufficio->get('field_luoghi')->entity ?? $sedeLegale;
      $telefono = self::telefono($ufficio->get('field_telefono')->value ?: $sede?->get('field_telefono')->value ?: $sedeLegale?->get('field_telefono')->value);
      // Tutte le e-mail dell'ufficio (o del responsabile, o della sede): nella pagina e nel
      // CSV tutte, nel JSON ANAC solo la prima (lo schema ne prevede una per ufficio).
      $email = [];
      foreach ([$ufficio, $persona, $sede] as $fonte) {
        if ($fonte && $fonte->hasField('field_email')) {
          $email = array_values(array_unique(array_filter(array_map(fn($v) => mb_strtolower(trim((string) $v['value'])), $fonte->get('field_email')->getValue()))));
          if ($email) {
            break;
          }
        }
      }
      $pec = $sede?->get('field_pec')->value ?: $sedeLegale?->get('field_pec')->value;

      $righe[$padre]['uffici'][] = [
        'tipologia' => $ufficio->get('field_tipologia_struttura')->entity?->label() === 'Dirigenza scolastica' ? 'Ufficio dirigenziale' : 'Ufficio non dirigenziale',
        'denominazione' => $ufficio->label(),
        'competenze' => self::competenze($ufficio),
        'nominativo' => $nominativo,
        'qualifica' => $qualifica,
        'contatti' => array_filter([
          'recapitoTelefonico' => $telefono,
          'postaElettronicaOrdinaria' => $email[0] ?? NULL,
          'postaElettronicaCertificata' => $pec ? mb_strtolower($pec) : NULL,
        ]),
        'url' => $ufficio->toUrl('canonical', ['absolute' => TRUE])->toString(),
        'email' => $email,
      ];
      $ultima = max($ultima, $ufficio->getChangedTime(), $persona?->getChangedTime() ?? 0);
    }

    return ['organi' => array_values($righe), 'ultima_modifica' => $ultima ?: \Drupal::time()->getRequestTime(), 'cache' => $cache];
  }

  /**
   * Documento JSON conforme allo schema ANAC art. 13 v1.0.
   */
  public static function json(array $dati): array {
    $sede = self::sedeLegale();
    $prima = \Drupal::state()->get(self::STATO_PRIMA_PUBBLICAZIONE);
    if (!$prima) {
      $prima = date('d/m/Y');
      \Drupal::state()->set(self::STATO_PRIMA_PUBBLICAZIONE, $prima);
    }
    $amministrazione = array_filter([
      'codiceFiscale' => preg_replace('/\D/', '', (string) $sede?->get('field_codice_fiscale')->value) ?: NULL,
      'denominazione' => \Drupal::config('system.site')->get('name'),
    ]);
    $organi = array_map(fn($o) => [
      'denominazione' => $o['denominazione'],
      'competenze' => $o['competenze'],
      'uffici' => array_map(fn($u) => array_diff_key($u, ['url' => TRUE, 'email' => TRUE]), $o['uffici']),
    ], $dati['organi']);

    $org = ['organi' => $organi];
    $organigramma = self::urlObbligo(self::OBBLIGO_ORGANIGRAMMA);
    if ($organigramma) {
      $org['organigramma'] = $organigramma;
    }
    return [
      '$schema' => self::SCHEMA,
      'intestazione' => [
        'amministrazione' => $amministrazione,
        'dataPrimaPubblicazione' => $prima,
        'dataUltimaModifica' => date('d/m/Y', $dati['ultima_modifica']),
      ],
      'orgPubblicheAmministrazioni' => $org,
    ];
  }

  /**
   * Righe CSV (intestazione compresa).
   */
  public static function csv(array $dati): string {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Organo', 'Competenze organo', 'Tipologia ufficio', 'Ufficio', 'Competenze ufficio', 'Responsabile', 'Qualifica', 'Telefono', 'Posta elettronica', 'PEC'], ';');
    foreach ($dati['organi'] as $o) {
      if (!$o['uffici']) {
        fputcsv($out, [$o['denominazione'], $o['competenze'], '', '', '', '', '', '', '', ''], ';');
      }
      foreach ($o['uffici'] as $u) {
        fputcsv($out, [$o['denominazione'], $o['competenze'], $u['tipologia'], $u['denominazione'], $u['competenze'], $u['nominativo'], $u['qualifica'],
          $u['contatti']['recapitoTelefonico'] ?? '', implode(', ', $u['email']), $u['contatti']['postaElettronicaCertificata'] ?? ''], ';');
      }
    }
    rewind($out);
    return stream_get_contents($out);
  }

  /**
   * Render array per la pagina dell'obbligo: tabelle e collegamenti ai dati.
   */
  public static function build(): array {
    $dati = self::dati();
    $e = fn($s) => Html::escape((string) $s);
    $mail = fn($m) => $m ? '<a href="mailto:' . $e($m) . '">' . $e($m) . '</a>' : '';

    // PEC: se è una sola per tutti gli uffici, una riga sotto la tabella.
    $pec = [];
    foreach ($dati['organi'] as $o) {
      foreach ($o['uffici'] as $u) {
        $pec[] = $u['contatti']['postaElettronicaCertificata'] ?? '';
      }
    }
    $pec = array_unique($pec);
    $pecUnica = count($pec) === 1 ? reset($pec) : '';

    $t1 = '';
    $t2 = '';
    foreach ($dati['organi'] as $o) {
      $t1 .= '<tr><td>' . $e($o['denominazione']) . '</td><td>' . $e($o['competenze']) . '</td></tr>';
      foreach ($o['uffici'] as $u) {
        $c = $u['contatti'];
        $contatti = array_filter([
          !empty($c['recapitoTelefonico']) ? 'Tel. <a href="tel:' . $e($c['recapitoTelefonico']) . '">' . $e($c['recapitoTelefonico']) . '</a>' : '',
          $u['email'] ? 'E-mail ' . implode('<br>', array_map($mail, $u['email'])) : '',
          !empty($c['postaElettronicaCertificata']) && !$pecUnica ? 'PEC ' . $mail($c['postaElettronicaCertificata']) : '',
        ]);
        $t2 .= '<tr><td><a href="' . $e($u['url']) . '">' . $e($u['denominazione']) . '</a></td><td>' . $e($u['competenze']) . '</td><td>' . $e($u['nominativo']) . '</td><td>' . implode('<br>', $contatti) . '</td></tr>';
      }
    }

    $csv = Url::fromRoute('custom_config_keryx.dati_art13', ['formato' => 'csv'])->toString();
    $json = Url::fromRoute('custom_config_keryx.dati_art13', ['formato' => 'json-anac'])->toString();
    $markup = '<div class="container-xxl my-4 custom-config-keryx-art13">'
      . '<p>Organi di indirizzo e di amministrazione e gestione e articolazione degli uffici, secondo lo <a href="https://www.anticorruzione.it/-/delibera-n.-495-del-25-settembre-2024">schema di pubblicazione ANAC</a> per l\'art. 13 del D.Lgs. 33/2013 (delibera ANAC n. 495/2024). Dati aggiornati al ' . date('d/m/Y', $dati['ultima_modifica']) . '.</p>'
      . '<p><a class="btn btn-outline-primary btn-sm me-2" href="' . $e($csv) . '">↓ CSV</a><a class="btn btn-outline-primary btn-sm" href="' . $e($json) . '">↓ JSON ANAC</a></p>'
      . '<h3 class="h5 mt-4">Organi di indirizzo e di amministrazione e gestione</h3>'
      . '<div class="table-responsive"><table class="table table-striped"><caption>Organi e competenze (art. 13, c. 1, lett. a)</caption><thead><tr><th scope="col">Organo</th><th scope="col">Competenze</th></tr></thead><tbody>' . $t1 . '</tbody></table></div>'
      . '<h3 class="h5 mt-4">Articolazione degli uffici</h3>'
      . '<div class="table-responsive"><table class="table table-striped"><caption>Uffici, competenze, responsabili e recapiti (art. 13, c. 1, lett. b e d)</caption><thead><tr><th scope="col">Ufficio</th><th scope="col">Competenze</th><th scope="col">Responsabile</th><th scope="col">Contatti</th></tr></thead><tbody>' . $t2 . '</tbody></table></div>'
      . ($pecUnica ? '<p>Posta elettronica certificata (PEC) dell\'Istituto: ' . $mail($pecUnica) . '</p>' : '')
      . '</div>';

    $build = ['#markup' => $markup, '#weight' => 50];
    $dati['cache']->applyTo($build);
    return $build;
  }

  /**
   * Competenze della struttura per l'AT: la descrizione breve.
   */
  protected static function competenze(NodeInterface $nodo): string {
    return trim((string) $nodo->get('field_abstract')->value);
  }

  /**
   * Responsabile della struttura, risalendo "Dipende da" se manca.
   *
   * @return array
   *   [nominativo, qualifica, persona|null].
   */
  protected static function responsabile(NodeInterface $nodo): array {
    $visti = [];
    while ($nodo && !isset($visti[$nodo->id()])) {
      $visti[$nodo->id()] = TRUE;
      $persone = $nodo->get('field_persona_responsabile')->referencedEntities();
      if ($persone) {
        $nomi = implode(', ', array_map(fn($p) => $p->label(), $persone));
        $ruoli = implode(', ', array_unique(array_filter(array_map(fn($p) => $p->get('field_ruolo_persona')->entity?->label(), $persone))));
        return [$nomi, $ruoli, reset($persone)];
      }
      $nodo = $nodo->get('field_struttura_organizzativa')->entity;
    }
    return ['', '', NULL];
  }

  /**
   * Telefono nel formato dello schema ANAC (es. "0306481322").
   */
  protected static function telefono(?string $numero): ?string {
    if (!$numero) {
      return NULL;
    }
    $cifre = preg_replace('/\D/', '', $numero);
    $cifre = preg_replace('/^(0039|39)(?=[03])/', '', $cifre);
    return $cifre ?: NULL;
  }

  /**
   * Luogo sede legale.
   */
  protected static function sedeLegale(): ?NodeInterface {
    $sedi = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'luogo', 'field_sede_legale' => 1]);
    return $sedi ? reset($sedi) : NULL;
  }

  /**
   * URL assoluto della pagina di un obbligo, se esiste.
   */
  protected static function urlObbligo(int $tid): ?string {
    $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($tid);
    return $term ? $term->toUrl('canonical', ['absolute' => TRUE])->toString() : NULL;
  }

}
