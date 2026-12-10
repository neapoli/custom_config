<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Attività e procedimenti: tipologie di procedimento (D.Lgs. 33/2013, art. 35, c. 1).
 *
 * Per ciascuna tipologia di procedimento: descrizione e riferimenti normativi,
 * unità organizzativa responsabile dell'istruttoria, responsabile del
 * procedimento e del provvedimento finale con i recapiti, modalità per avere
 * informazioni, termine di conclusione, autocertificazione o silenzio,
 * strumenti di tutela, servizio online, pagamenti, titolare del potere
 * sostitutivo; per i procedimenti a istanza di parte documenti e uffici.
 *
 * Elenco standard dei procedimenti di una scuola, uguale per tutte le scuole
 * (base: tabella dell'IC Marvasi Vizzone, con norme e termini verificati).
 * Uffici e recapiti si ricavano dalle strutture organizzative scelte nelle
 * impostazioni di keryx (scheda Amministrazione Trasparente). Termine: quello
 * della norma specifica, altrimenti 30 giorni (L. 241/1990, art. 2, c. 2).
 * Potere sostitutivo (L. 241/1990, art. 2, c. 9-bis): il Dirigente scolastico
 * per i procedimenti di cui non è responsabile; per gli altri il soggetto
 * individuato dall'Ufficio scolastico regionale, indicato nelle impostazioni.
 */
class Procedimenti {

  /**
   * Obblighi keryx.
   */
  const OBBLIGO = 9481;
  const OBBLIGO_RECAPITI = 9483;

  /**
   * Gruppi di procedimenti e ufficio predefinito (espressione sul titolo).
   */
  const GRUPPI = [
    'alunni' => ['Alunni e famiglie', '/didattic|alunn/i'],
    'personale' => ['Personale', '/personale/i'],
    'contabilita' => ['Contabilità e fornitori', '/contabilit/i'],
    'dirigenza' => ['Accesso, trasparenza e protezione dei dati', NULL],
  ];

  /**
   * Termine generale (L. 241/1990, art. 2, c. 2).
   */
  const TERMINE_GENERALE = '30 giorni (L. 241/1990, art. 2, c. 2)';

  /**
   * Indirizzi Normattiva.
   */
  protected static function nir(string $urn): string {
    return 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:' . $urn;
  }

  /**
   * Elenco standard dei procedimenti.
   *
   * @return array
   *   id => [gruppo, titolo, descrizione, norme [[testo, url]], termine,
   *   silenzio|null, servizio online url|null, modalità].
   */
  public static function elenco(): array {
    $l241 = 'stato:legge:1990-08-07;241';
    $d33 = 'stato:decreto.legislativo:2013-03-14;33';
    $d165 = 'stato:decreto.legislativo:2001-03-30;165';
    $p445 = 'stato:decreto.del.presidente.della.repubblica:2000-12-28;445';
    $modulo = 'Domanda alla segreteria (di persona, per posta elettronica o PEC) con il modulo disponibile nella modulistica del sito.';
    return [
      'iscrizioni' => ['alunni', 'Iscrizione alunni', 'Iscrizione alla scuola dell\'infanzia e alle classi prime della scuola primaria e secondaria di primo grado.', [['D.L. 95/2012, art. 7, c. 28 (iscrizioni online)', self::nir('stato:decreto.legge:2012-07-06;95~art7')], ['D.P.R. 89/2009', self::nir('stato:decreto.del.presidente.della.repubblica:2009-03-20;89')]], 'Nei termini fissati ogni anno dalla nota del Ministero dell\'istruzione e del merito sulle iscrizioni', NULL, 'https://unica.istruzione.gov.it/portale/it/orientamento/iscrizioni', 'Per le classi prime della primaria e della secondaria domanda online sulla piattaforma Unica; per la scuola dell\'infanzia secondo le modalità della nota annuale.'],
      'nulla_osta' => ['alunni', 'Nulla osta al trasferimento dell\'alunno', 'Rilascio del nulla osta per il trasferimento ad altra scuola in corso d\'anno.', [['L. 241/1990, art. 2', self::nir($l241 . '~art2')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'certificati_alunni' => ['alunni', 'Certificati e attestazioni per gli alunni', 'Certificati di iscrizione e frequenza, attestazioni e copie dei documenti scolastici. Nei rapporti con le pubbliche amministrazioni i certificati sono sostituiti dalle dichiarazioni sostitutive.', [['D.P.R. 445/2000, art. 40', self::nir($p445 . '~art40')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'diploma' => ['alunni', 'Diploma di licenza del primo ciclo e certificazioni', 'Rilascio del diploma conclusivo del primo ciclo di istruzione, della certificazione delle competenze e dei certificati sostitutivi.', [['D.Lgs. 62/2017', self::nir('stato:decreto.legislativo:2017-04-13;62')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'ferie_permessi' => ['personale', 'Ferie e permessi del personale', 'Concessione di ferie, permessi retribuiti e brevi al personale docente e ATA.', [['CCNL comparto Istruzione e ricerca', 'https://www.aranagenzia.it/contrattazione/comparti/comparto-dellistruzione-e-della-ricerca/contratti/14461-ccnl-comparto']], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'congedi' => ['personale', 'Congedi parentali e per la cura dei figli', 'Congedi di maternità, paternità e parentali, riposi giornalieri e congedi per la malattia del figlio.', [['D.Lgs. 151/2001', self::nir('stato:decreto.legislativo:2001-03-26;151')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'legge104' => ['personale', 'Permessi per l\'assistenza a persone con disabilità', 'Permessi mensili e altre agevolazioni per l\'assistenza a familiari con disabilità grave o per il lavoratore con disabilità.', [['L. 104/1992, art. 33', self::nir('stato:legge:1992-02-05;104~art33')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'aspettative' => ['personale', 'Aspettative del personale', 'Aspettative per motivi di famiglia, personali, di studio e per altre cause previste dal contratto.', [['CCNL comparto Istruzione e ricerca', 'https://www.aranagenzia.it/contrattazione/comparti/comparto-dellistruzione-e-della-ricerca/contratti/14461-ccnl-comparto']], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'incarichi_extra' => ['personale', 'Autorizzazione a incarichi esterni e alla libera professione', 'Autorizzazione al personale a svolgere incarichi retribuiti per altri soggetti e, per i docenti, all\'esercizio della libera professione.', [['D.Lgs. 165/2001, art. 53, cc. 7 e 10', self::nir($d165 . '~art53')], ['D.Lgs. 297/1994, art. 508, c. 15', self::nir('stato:decreto.legislativo:1994-04-16;297~art508')]], '30 giorni dalla richiesta (D.Lgs. 165/2001, art. 53, c. 10)', 'Decorso il termine, l\'autorizzazione si intende accordata se l\'incarico è conferito da un\'amministrazione pubblica, negata negli altri casi (D.Lgs. 165/2001, art. 53, c. 10).', NULL, $modulo],
      'certificati_servizio' => ['personale', 'Certificati di servizio del personale', 'Rilascio di certificati e dichiarazioni di servizio al personale in servizio o cessato. Nei rapporti con le pubbliche amministrazioni sono sostituiti dalle dichiarazioni sostitutive.', [['D.P.R. 445/2000, art. 40', self::nir($p445 . '~art40')]], self::TERMINE_GENERALE, NULL, NULL, $modulo],
      'mobilita' => ['personale', 'Domande di mobilità del personale', 'Domande di trasferimento e passaggio del personale docente e ATA, presentate online e istruite dalla scuola per la parte di competenza.', [['Contratto integrativo e ordinanza annuale del Ministero sulla mobilità', '']], 'Nei termini fissati ogni anno dall\'ordinanza sulla mobilità', NULL, 'https://www.istruzione.it/polis/Istanzeonline.htm', 'Domanda online su Istanze online del Ministero.'],
      'fatture' => ['contabilita', 'Pagamento delle fatture ai fornitori', 'Pagamento delle fatture elettroniche dei fornitori di beni e servizi.', [['D.Lgs. 231/2002, art. 4', self::nir('stato:decreto.legislativo:2002-10-09;231~art4')], ['L. 244/2007, art. 1, cc. 209-214 (fattura elettronica)', self::nir('stato:legge:2007-12-24;244~art1')]], '30 giorni dal ricevimento della fattura (D.Lgs. 231/2002, art. 4)', NULL, NULL, 'Fattura elettronica tramite il Sistema di interscambio, con il codice univoco dell\'ufficio indicato nella pagina dei contatti.'],
      'accesso_atti' => ['dirigenza', 'Accesso ai documenti amministrativi', 'Accesso ai documenti da parte di chi ha un interesse diretto, concreto e attuale.', [['L. 241/1990, artt. 22-25', self::nir($l241 . '~art22')], ['D.P.R. 184/2006', self::nir('stato:decreto.del.presidente.della.repubblica:2006-04-12;184')]], '30 giorni dalla richiesta (L. 241/1990, art. 25, c. 4)', 'Decorsi 30 giorni la richiesta si intende respinta (L. 241/1990, art. 25, c. 4).', NULL, 'Richiesta motivata alla segreteria, per posta elettronica o PEC.'],
      'accesso_civico' => ['dirigenza', 'Accesso civico semplice', 'Richiesta di documenti, informazioni o dati che la scuola deve pubblicare e non ha pubblicato.', [['D.Lgs. 33/2013, art. 5, c. 1', self::nir($d33 . '~art5')]], '30 giorni dalla richiesta (D.Lgs. 33/2013, art. 5, c. 6)', NULL, NULL, 'Richiesta senza motivazione al Responsabile della trasparenza, per posta elettronica o PEC.'],
      'accesso_generalizzato' => ['dirigenza', 'Accesso civico generalizzato', 'Richiesta di dati e documenti detenuti dalla scuola ulteriori rispetto a quelli da pubblicare, nei limiti dell\'art. 5-bis.', [['D.Lgs. 33/2013, artt. 5, c. 2, e 5-bis', self::nir($d33 . '~art5bis')]], '30 giorni dalla richiesta (D.Lgs. 33/2013, art. 5, c. 6)', 'In caso di diniego o mancata risposta si può chiedere il riesame al Responsabile della prevenzione della corruzione e della trasparenza, che decide entro 20 giorni (D.Lgs. 33/2013, art. 5, c. 7).', NULL, 'Richiesta senza motivazione all\'ufficio che detiene i dati, per posta elettronica o PEC.'],
      'privacy' => ['dirigenza', 'Diritti sulla protezione dei dati personali', 'Accesso, rettifica, cancellazione, limitazione, portabilità e opposizione al trattamento dei dati personali.', [['Regolamento (UE) 2016/679, artt. 12-22', 'https://eur-lex.europa.eu/legal-content/IT/TXT/?uri=CELEX:32016R0679']], 'Un mese dalla richiesta, prorogabile di due mesi (Regolamento (UE) 2016/679, art. 12, par. 3)', NULL, NULL, 'Richiesta al titolare del trattamento (la scuola) o al responsabile della protezione dei dati, ai recapiti indicati nell\'informativa privacy.'],
    ];
  }

  /**
   * Strutture pubblicate per nid.
   */
  protected static function strutture(): array {
    return \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
  }

  /**
   * Struttura del gruppo: scelta nelle impostazioni o predefinita.
   */
  public static function strutturaGruppo(string $gruppo): ?NodeInterface {
    $tutte = self::strutture();
    $scelta = (int) (\Drupal::config('custom_config_keryx.settings')->get('procedimenti_strutture')[$gruppo] ?? 0);
    if ($scelta && isset($tutte[$scelta])) {
      return $tutte[$scelta];
    }
    if ($gruppo === 'dirigenza') {
      return PerlaPa::dirigenza();
    }
    $espressione = self::GRUPPI[$gruppo][1] ?? NULL;
    uasort($tutte, fn($a, $b) => strnatcasecmp($a->label(), $b->label()));
    foreach ($tutte as $struttura) {
      if ($espressione && preg_match($espressione, $struttura->label()) && $struttura->get('field_tipologia_struttura')->entity?->label() === 'Segreteria') {
        return $struttura;
      }
    }
    return PerlaPa::dirigenza();
  }

  /**
   * Responsabili della struttura (o di quella da cui dipende).
   *
   * @return \Drupal\node\NodeInterface[]
   */
  protected static function responsabili(?NodeInterface $struttura): array {
    $visti = [];
    while ($struttura && !isset($visti[$struttura->id()])) {
      $visti[$struttura->id()] = TRUE;
      $persone = $struttura->get('field_persona_responsabile')->referencedEntities();
      if ($persone) {
        return $persone;
      }
      $struttura = $struttura->get('field_struttura_organizzativa')->entity;
    }
    return [];
  }

  /**
   * Primo responsabile (per il Dirigente scolastico).
   */
  protected static function responsabile(?NodeInterface $struttura): ?NodeInterface {
    return self::responsabili($struttura)[0] ?? NULL;
  }

  /**
   * Tutte le e-mail della struttura, in minuscolo e senza doppioni.
   */
  protected static function email(NodeInterface $struttura): array {
    return array_values(array_unique(array_filter(array_map(fn($v) => mb_strtolower(trim((string) $v['value'])), $struttura->get('field_email')->getValue()))));
  }

  /**
   * Recapiti HTML di una struttura: link alla scheda, responsabili, e-mail, telefono.
   */
  protected static function recapiti(?NodeInterface $struttura): string {
    if (!$struttura) {
      return '';
    }
    $e = fn($s) => Html::escape((string) $s);
    $html = '<a href="' . $e($struttura->toUrl()->toString()) . '">' . $e($struttura->label()) . '</a>';
    $persone = self::responsabili($struttura);
    if ($persone) {
      $html .= '<br>' . $e(implode(', ', array_map(fn($p) => $p->label(), $persone)));
    }
    foreach (self::email($struttura) as $email) {
      $html .= '<br><a href="mailto:' . $e($email) . '">' . $e($email) . '</a>';
    }
    $sede = $struttura->get('field_luoghi')->entity;
    $telefono = $struttura->get('field_telefono')->value ?: $sede?->get('field_telefono')->value;
    if ($telefono) {
      $html .= '<br>Tel. ' . $e($telefono);
    }
    return $html;
  }

  /**
   * Procedimenti attivi (non disattivati nelle impostazioni).
   */
  public static function attivi(): array {
    $esclusi = \Drupal::config('custom_config_keryx.settings')->get('procedimenti_esclusi') ?? [];
    return array_diff_key(self::elenco(), array_flip($esclusi));
  }

  /**
   * Tabella della pagina 9481 e note comuni.
   */
  public static function build(): array {
    $e = fn($s) => Html::escape((string) $s);
    $config = \Drupal::config('custom_config_keryx.settings');
    $dirigenza = PerlaPa::dirigenza();
    $ds = self::responsabile($dirigenza);
    $sostituto = self::sostituto(TRUE);
    $righe = '';
    foreach (self::GRUPPI as $gruppo => [$nomeGruppo]) {
      $procedimenti = array_filter(self::attivi(), fn($p) => $p[0] === $gruppo);
      if (!$procedimenti) {
        continue;
      }
      $struttura = self::strutturaGruppo($gruppo);
      $righe .= '<tr><th scope="rowgroup" colspan="6" class="bg-light">' . $e($nomeGruppo) . '</th></tr>';
      foreach ($procedimenti as [, $titolo, $descrizione, $norme, $termine, $silenzio, $online, $modalita]) {
        $n = implode('; ', array_map(fn($x) => $x[1] ? '<a href="' . $e($x[1]) . '">' . $e($x[0]) . '</a>' : $e($x[0]), $norme));
        $righe .= '<tr><th scope="row"><strong>' . $e($titolo) . '</strong><br><span class="small">' . $e($descrizione) . '</span><br><span class="small">Norme: ' . $n . '</span></th>'
          . '<td>' . self::recapiti($struttura) . '</td>'
          . '<td>' . ($ds ? $e($ds->label()) . ', ' : '') . 'Dirigente scolastico</td>'
          . '<td>' . $e($termine) . ($silenzio ? '<br><span class="small">' . $e($silenzio) . '</span>' : '') . '</td>'
          . '<td>' . $e($modalita) . ($online ? '<br><a href="' . $e($online) . '">Servizio online</a>' : '') . '</td>'
          . '<td>' . $sostituto . '</td></tr>';
      }
    }

    $servizi = Url::fromUserInput('/servizi')->toString();
    $csv = Url::fromRoute('custom_config_keryx.dati_procedimenti')->toString();
    $html = '<p>Procedimenti della scuola con le informazioni dell\'art. 35, c. 1, del D.Lgs. 33/2013. Uffici, responsabili e recapiti sono quelli delle strutture organizzative; orari e sedi sono nelle schede degli uffici. Le informazioni sui singoli servizi sono anche nella sezione <a href="' . $e($servizi) . '">Servizi</a>.</p>'
      . '<div class="table-responsive"><table class="table table-sm" id="potere-sostitutivo"><caption>Tipologie di procedimento (D.Lgs. 33/2013, art. 35, c. 1)</caption><thead><tr><th scope="col">Procedimento e norme</th><th scope="col">Ufficio responsabile dell\'istruttoria e recapiti</th><th scope="col">Responsabile del provvedimento finale</th><th scope="col">Termine di conclusione</th><th scope="col">Come si presenta l\'istanza</th><th scope="col">Titolare del potere sostitutivo (L. 241/1990, art. 2, c. 9-bis)</th></tr></thead><tbody>' . $righe . '</tbody></table></div>'
      . '<p><a class="btn btn-outline-primary btn-sm" href="' . $e($csv) . '">↓ CSV</a></p>'
      . '<h3 class="h5 mt-4">Informazioni comuni a tutti i procedimenti</h3><ul>'
      . '<li><strong>Informazioni sui procedimenti in corso</strong>: all\'ufficio responsabile dell\'istruttoria, ai recapiti indicati.</li>'
      . '<li><strong>Dichiarazioni sostitutive</strong>: stati, qualità personali e fatti si possono dichiarare con dichiarazioni sostitutive di certificazione o dell\'atto di notorietà (D.P.R. 445/2000, artt. 46 e 47); la scuola acquisisce d\'ufficio i dati già in possesso delle pubbliche amministrazioni (art. 43).</li>'
      . '<li><strong>Potere sostitutivo in caso di inerzia</strong> (L. 241/1990, art. 2, cc. 9-bis e 9-ter): il titolare è indicato per ciascun procedimento nella tabella; per i procedimenti di cui non è responsabile il Dirigente scolastico è il Dirigente scolastico' . ($ds ? ' (' . $e($ds->label()) . ')' : '') . '. Decorso il termine, l\'interessato può rivolgersi al titolare del potere sostitutivo, che conclude il procedimento entro la metà del termine originario.</li>'
      . '<li><strong>Strumenti di tutela</strong>: ricorso al Tribunale amministrativo regionale entro 60 giorni (D.Lgs. 104/2010, art. 29) o ricorso straordinario al Presidente della Repubblica entro 120 giorni (D.P.R. 1199/1971, art. 9); contro il silenzio, ricorso al TAR (D.Lgs. 104/2010, art. 117); per l\'accesso ai documenti e l\'accesso civico, ricorso al TAR entro 30 giorni (D.Lgs. 104/2010, art. 116) o, per l\'accesso ai documenti, alla Commissione per l\'accesso ai documenti amministrativi (L. 241/1990, art. 25, c. 4). Per i procedimenti relativi al rapporto di lavoro del personale, giudice ordinario in funzione di giudice del lavoro (D.Lgs. 165/2001, art. 63).</li>'
      . '<li><strong>Pagamenti</strong>: i pagamenti a favore della scuola si effettuano con il sistema pagoPA, tramite Pago In Rete (D.Lgs. 82/2005, art. 5).</li>'
      . '</ul>';

    $build = [
      '#markup' => Markup::create('<section class="section pt-5 pb-0 full-width custom-config-keryx-procedimenti"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
      '#weight' => 100,
    ];
    (new CacheableMetadata())
      ->addCacheTags(['node_list:struttura_organizzativa', 'node_list:persona', 'node_list:luogo'])
      ->addCacheableDependency($config)
      ->applyTo($build);
    return $build;
  }

  /**
   * Pagina 9483: recapiti degli uffici scelti per le dichiarazioni sostitutive.
   *
   * L'art. 35, c. 3, chiede recapiti telefonici e casella di posta elettronica
   * istituzionale: keryx mostra le schede delle strutture, qui i recapiti.
   */
  public static function buildRecapiti(): array {
    $config = \Drupal::config('custom_config_keryx.settings');
    $scelte = array_map('intval', $config->get('dichiarazioni_strutture') ?? []);
    $build = [];
    $strutture = array_intersect_key(self::strutture(), array_flip($scelte));
    if ($strutture) {
      $e = fn($s) => Html::escape((string) $s);
      $voci = '';
      foreach ($strutture as $struttura) {
        $voci .= '<li>' . self::recapiti($struttura) . '</li>';
      }
      $pec = '';
      $sedi = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'luogo', 'field_sede_legale' => 1]);
      $sede = $sedi ? reset($sedi) : NULL;
      if ($sede && $sede->get('field_pec')->value) {
        $pec = '<p>Posta elettronica certificata: <a href="mailto:' . $e(mb_strtolower($sede->get('field_pec')->value)) . '">' . $e(mb_strtolower($sede->get('field_pec')->value)) . '</a></p>';
      }
      $html = '<p>Uffici responsabili delle attività volte a gestire, garantire e verificare la trasmissione dei dati o l\'accesso diretto agli stessi da parte delle amministrazioni procedenti, per l\'acquisizione d\'ufficio dei dati e i controlli sulle dichiarazioni sostitutive (D.Lgs. 33/2013, art. 35, c. 3; D.P.R. 445/2000, artt. 43 e 72):</p><ul>' . $voci . '</ul>' . $pec;
      $build = [
        '#markup' => Markup::create('<section class="section pt-5 pb-0 full-width custom-config-keryx-procedimenti"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
        '#weight' => 100,
      ];
    }
    (new CacheableMetadata())
      ->addCacheTags(['node_list:struttura_organizzativa', 'node_list:persona', 'node_list:luogo'])
      ->addCacheableDependency($config)
      ->applyTo($build);
    return $build;
  }

  /**
   * CSV dei procedimenti.
   */
  /**
   * Titolare del potere sostitutivo dei procedimenti di cui è responsabile il Dirigente
   * scolastico (impostazioni), in HTML o in testo per il CSV.
   */
  public static function sostituto(bool $html): string {
    $config = \Drupal::config('custom_config_keryx.settings');
    $nome = trim((string) $config->get('procedimenti_potere_sostitutivo')) ?: 'il soggetto individuato dall\'Ufficio scolastico regionale';
    $url = trim((string) $config->get('procedimenti_potere_sostitutivo_url'));
    $nome = mb_strtoupper(mb_substr($nome, 0, 1)) . mb_substr($nome, 1);
    if (!$html) {
      return $nome . ($url ? ' (' . $url . ')' : '');
    }
    return Html::escape($nome) . ($url ? ' (<a href="' . Html::escape($url) . '">riferimenti</a>)' : '');
  }

  public static function csv(): string {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Gruppo', 'Procedimento', 'Descrizione', 'Norme', 'Ufficio responsabile dell\'istruttoria', 'E-mail ufficio', 'Responsabile del provvedimento finale', 'Termine', 'Silenzio o effetti del decorso del termine', 'Modalità', 'Servizio online', 'Titolare del potere sostitutivo'], ';');
    $sostituto = self::sostituto(FALSE);
    $ds = self::responsabile(PerlaPa::dirigenza());
    foreach (self::attivi() as [$gruppo, $titolo, $descrizione, $norme, $termine, $silenzio, $online, $modalita]) {
      $s = self::strutturaGruppo($gruppo);
      fputcsv($out, [self::GRUPPI[$gruppo][0], $titolo, $descrizione, implode('; ', array_column($norme, 0)), $s?->label(), $s ? implode(', ', self::email($s)) : '', ($ds ? $ds->label() . ', ' : '') . 'Dirigente scolastico', $termine, $silenzio, $modalita, $online, $sostituto], ';');
    }
    rewind($out);
    return stream_get_contents($out);
  }

}
