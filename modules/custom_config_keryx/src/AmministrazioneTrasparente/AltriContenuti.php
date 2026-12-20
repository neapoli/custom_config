<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\keryx\Helper\Helper;

/**
 * Altri contenuti: accesso civico, catalogo dei dati, regolamenti, obiettivi di accessibilità.
 *
 * Riquadri generici, con i dati della scuola già presenti in keryx (Dirigenza scolastica,
 * sede legale, codice IPA) e nelle impostazioni (titolare del potere sostitutivo, indirizzo
 * del PTPCT dell'USR):
 * - 9565 Accesso civico "semplice" (D.Lgs. 33/2013, art. 5, cc. 1, 3, 4 e 6; L. 241/1990,
 *   art. 2, c. 9-bis);
 * - 9566 Accesso civico "generalizzato" (art. 5, cc. 2, 3, 5, 6 e 7; art. 5-bis);
 * - 9568 Catalogo dei dati, metadati e banche dati (D.Lgs. 82/2005, artt. 52 e 53): i dati
 *   in formato aperto che il sito pubblica;
 * - 9569 Regolamenti sull'accesso telematico e il riutilizzo dei dati (CAD, art. 52);
 * - 9570 Obiettivi di accessibilità (D.L. 179/2012, art. 9, c. 7): pagina AGID dell'ente,
 *   dal codice IPA della sede legale.
 * Allegato 2 della delibera ANAC 430/2016 (obblighi applicabili alle scuole).
 */
class AltriContenuti extends Procedimenti {

  const SEMPLICE = 9565;
  const GENERALIZZATO = 9566;
  const CATALOGO = 9568;
  const REGOLAMENTI = 9569;
  const ACCESSIBILITA = 9570;

  /**
   * Obblighi gestiti.
   */
  public static function gestisce(int $obbligo): bool {
    return in_array($obbligo, [self::SEMPLICE, self::GENERALIZZATO, self::CATALOGO, self::REGOLAMENTI, self::ACCESSIBILITA], TRUE);
  }

  /**
   * Riquadro di un obbligo.
   */
  public static function riquadro(int $obbligo): array {
    $html = match ($obbligo) {
      self::SEMPLICE, self::GENERALIZZATO => self::accessoCivico($obbligo === self::GENERALIZZATO),
      self::CATALOGO => self::catalogo(),
      self::REGOLAMENTI => self::regolamenti(),
      self::ACCESSIBILITA => self::accessibilita(),
      default => '',
    };
    return [
      '#markup' => Markup::create('<div class="p-5 border w-75">' . $html . '</div>'),
      '#weight' => 100,
      '#cache' => [
        'tags' => ['node_list:struttura_organizzativa', 'node_list:persona', 'node_list:luogo', 'config:custom_config_keryx.settings', 'config:keryx.settings', 'config:system.menu.small-prints'],
        'max-age' => 86400,
      ],
    ];
  }

  /**
   * Indirizzo di una pagina di Amministrazione trasparente (obbligo).
   */
  protected static function pagina(int $obbligo): string {
    return Url::fromRoute('entity.taxonomy_term.canonical', ['taxonomy_term' => $obbligo])->toString();
  }

  /**
   * Collegamento del menu "small-prints" di keryx (piè di pagina) con il titolo indicato.
   *
   * @return array|null
   *   [titolo, indirizzo] o NULL se la scuola non ha la voce.
   */
  protected static function piePagina(string $espressione): ?array {
    $voci = \Drupal::entityTypeManager()->getStorage('menu_link_content')->loadByProperties(['menu_name' => 'small-prints', 'enabled' => 1]);
    foreach ($voci as $voce) {
      if (preg_match($espressione, (string) $voce->getTitle())) {
        return [(string) $voce->getTitle(), $voce->getUrlObject()->toString()];
      }
    }
    return NULL;
  }

  /**
   * Accesso civico semplice o generalizzato.
   */
  protected static function accessoCivico(bool $generalizzato): string {
    $e = fn($s) => Html::escape((string) $s);
    $config = \Drupal::config('custom_config_keryx.settings');
    $dirigenza = PerlaPa::dirigenza();
    $ds = self::responsabile($dirigenza);
    $sede = Pagamenti::datiFatturazione();
    $usr = (string) \Drupal::config('keryx.settings')->get('usr_ptpct_url');
    $rpct = 'al Responsabile della prevenzione della corruzione e della trasparenza, che per le istituzioni scolastiche è il Direttore generale dell\'Ufficio scolastico regionale'
      . ($usr ? ' (<a href="' . $e($usr) . '" target="_blank">Piano triennale e recapiti</a>)' : '');
    // Accesso civico semplice: il titolare del potere sostitutivo è quello individuato dal
    // PTPCT dell'USR (per le scuole lombarde il RPCT, Direttore generale dell'USR: PTPCT
    // 2025-2027); se non impostato, il RPCT dell'USR.
    $sostituto = trim((string) $config->get('accesso_civico_potere_sostitutivo'));
    $sostitutoUrl = trim((string) $config->get('accesso_civico_potere_sostitutivo_url')) ?: $usr;
    $sostituto = ($sostituto ? $e($sostituto) : 'il Responsabile della prevenzione della corruzione e della trasparenza, Direttore generale dell\'Ufficio scolastico regionale, come indicato nel Piano triennale')
      . ($sostitutoUrl ? ' (<a href="' . $e($sostitutoUrl) . '" target="_blank">riferimenti</a>)' : '');

    $recapiti = '<p class="mb-1"><strong>Responsabile della trasmissione e della pubblicazione dei dati</strong>: ' . ($ds ? $e($ds->label()) . ', ' : '') . 'Dirigente scolastico.</p>'
      . '<p>' . self::recapiti($dirigenza) . (isset($sede['PEC']) ? '<br>PEC: <a href="mailto:' . $e($sede['PEC']) . '">' . $e($sede['PEC']) . '</a>' : '') . '</p>';

    if (!$generalizzato) {
      return '<h2 class="h5">Come presentare la richiesta</h2>'
        . '<p>Chiunque può chiedere la pubblicazione di documenti, informazioni o dati che l\'Istituto è obbligato a pubblicare e che non sono presenti in Amministrazione trasparente (D.Lgs. 33/2013, art. 5, c. 1). La richiesta è gratuita, non va motivata e si presenta, anche per posta elettronica o PEC, all\'Istituto oppure ' . $rpct . ' (art. 5, c. 3).</p>'
        . $recapiti
        . '<p>Entro 30 giorni l\'Istituto pubblica i dati e comunica al richiedente il collegamento (art. 5, c. 6). In caso di ritardo o mancata risposta ci si può rivolgere al titolare del potere sostitutivo: ' . $sostituto . ' (L. 241/1990, art. 2, c. 9-bis).</p>'
        . '<p class="mb-0">I moduli per la richiesta, se pubblicati, sono elencati in fondo alla pagina.</p>';
    }
    return '<h2 class="h5">Come presentare la richiesta</h2>'
      . '<p>Chiunque può chiedere i dati e i documenti detenuti dall\'Istituto, ulteriori rispetto a quelli pubblicati, nel rispetto dei limiti a tutela di interessi pubblici e privati (D.Lgs. 33/2013, artt. 5, c. 2, e 5-bis). La richiesta è gratuita, salvo il rimborso del costo per la riproduzione su supporti materiali, non va motivata e si presenta, anche per posta elettronica o PEC, all\'Istituto, che detiene i dati (art. 5, cc. 3 e 4).</p>'
      . $recapiti
      . '<p>L\'Istituto risponde con provvedimento motivato entro 30 giorni; se ci sono controinteressati, li informa e il termine resta sospeso fino alle loro eventuali opposizioni, da presentare entro 10 giorni (art. 5, cc. 5 e 6). In caso di diniego totale o parziale o di mancata risposta, il richiedente può chiedere il riesame ' . $rpct . ', che decide entro 20 giorni, oppure ricorrere al Tribunale amministrativo regionale (art. 5, c. 7; D.Lgs. 104/2010, art. 116).</p>'
      . '<p>Le richieste e i loro esiti sono riportati nel <a href="' . $e(self::pagina(9567)) . '">Registro degli accessi</a>. I moduli per la richiesta, se pubblicati, sono elencati in fondo alla pagina.</p>';
  }

  /**
   * Dati in formato aperto pubblicati dal sito.
   */
  protected static function catalogo(): string {
    $e = fn($s) => Html::escape((string) $s);
    $config = \Drupal::config('custom_config_keryx.settings');
    $rotta = fn(string $nome, array $p) => Url::fromRoute($nome, $p)->toString();
    // Dataset: [nome, obbligo, norma, [formato => indirizzo]]
    $dati = [
      ['Articolazione degli uffici e organi', Articolazione::OBBLIGO, 'D.Lgs. 33/2013, art. 13', [
        'CSV' => $rotta('custom_config_keryx.dati_art13', ['formato' => 'csv']),
        'JSON (schema ANAC)' => $rotta('custom_config_keryx.dati_art13', ['formato' => 'json-anac']),
      ]],
      ['Tipologie di procedimento', 9481, 'D.Lgs. 33/2013, art. 35', [
        'CSV' => $rotta('custom_config_keryx.dati_procedimenti', []),
      ]],
    ];
    if ($config->get('premi_art20')) {
      $dati[] = ['Ammontare dei premi al personale', Premi::AMMONTARE, 'D.Lgs. 33/2013, art. 20', [
        'CSV' => $rotta('custom_config_keryx.dati_premi', ['formato' => 'csv']),
        'JSON' => $rotta('custom_config_keryx.dati_premi', ['formato' => 'json']),
      ]];
    }
    foreach ([
      'preventivo' => ['Bilancio preventivo (programma annuale): entrate e spese', Bilanci::PREVENTIVO, 'D.Lgs. 33/2013, art. 29, c. 1'],
      'consuntivo' => ['Bilancio consuntivo (conto finanziario): entrate e spese', Bilanci::CONSUNTIVO, 'D.Lgs. 33/2013, art. 29, c. 1'],
      'indicatori' => ['Indicatori di bilancio', Bilanci::INDICATORI, 'D.Lgs. 33/2013, art. 29, c. 2'],
    ] as $tipo => [$nome, $obbligo, $norma]) {
      if (Bilanci::pubblicati($tipo === 'indicatori' ? 'consuntivo' : $tipo)) {
        $dati[] = [$nome, $obbligo, $norma, [
          'CSV' => $rotta('custom_config_keryx.dati_bilanci', ['tipo' => $tipo, 'formato' => 'csv', 'esercizio' => 'tutti']),
          'JSON' => $rotta('custom_config_keryx.dati_bilanci', ['tipo' => $tipo, 'formato' => 'json', 'esercizio' => 'tutti']),
        ]];
      }
    }
    $dati[] = ['Atti amministrativi generali', AttiGenerali::OBBLIGO, 'D.Lgs. 33/2013, art. 12, c. 1', [
      'CSV' => $rotta('custom_config_keryx.dati_art12', ['formato' => 'csv']),
      'XLSX' => $rotta('custom_config_keryx.dati_art12', ['formato' => 'xlsx']),
    ]];
    $dati[] = ['Provvedimenti dei dirigenti (scelta del contraente)', ProvvedimentiSemestrali::OBBLIGO, 'D.Lgs. 33/2013, art. 23, c. 1', [
      'CSV' => $rotta('custom_config_keryx.dati_art23', ['formato' => 'csv']),
      'XLSX' => $rotta('custom_config_keryx.dati_art23', ['formato' => 'xlsx']),
      'JSON' => $rotta('custom_config_keryx.dati_art23', ['formato' => 'json']),
    ]];
    $dati[] = ['Relazioni degli organi di revisione', OrganiRevisione::OBBLIGO, 'D.Lgs. 33/2013, art. 31', [
      'CSV' => $rotta('custom_config_keryx.dati_art31', ['formato' => 'csv']),
      'JSON' => $rotta('custom_config_keryx.dati_art31', ['formato' => 'json']),
    ]];
    $dati[] = ['Dati sui pagamenti (prospetti trimestrali)', 9537, 'D.Lgs. 33/2013, art. 4-bis, c. 2', ['CSV allegati ai prospetti' => self::pagina(9537)]];
    $dati[] = ['Registro degli accessi', RegistroAccessi::OBBLIGO, 'Delibera ANAC 1309/2016, § 9', [
      'CSV' => $rotta('custom_config_keryx.dati_accessi', ['formato' => 'csv']),
      'XLSX' => $rotta('custom_config_keryx.dati_accessi', ['formato' => 'xlsx']),
      'JSON' => $rotta('custom_config_keryx.dati_accessi', ['formato' => 'json']),
    ]];

    $righe = '';
    foreach ($dati as [$nome, $obbligo, $norma, $formati]) {
      $link = implode(' ', array_map(fn($f, $u) => '<a class="btn btn-outline-primary btn-sm me-1 mb-1" href="' . $e($u) . '">' . $e($f) . '<span class="visually-hidden"> – ' . $e($nome) . '</span></a>', array_keys($formati), $formati));
      $righe .= '<tr><th scope="row"><a href="' . $e(self::pagina($obbligo)) . '">' . $e($nome) . '</a><br><span class="small fw-normal">' . $e($norma) . '</span></th><td>' . $link . '</td></tr>';
    }
    return '<h2 class="h5">Dati in formato aperto pubblicati dall\'Istituto</h2>'
      . '<p>Dati pubblicati in Amministrazione trasparente in formato tabellare aperto, scaricabili e riutilizzabili (D.Lgs. 33/2013, art. 7; D.Lgs. 82/2005, artt. 52 e 68). Sono aggiornati con le pagine da cui provengono; i documenti sono pubblicati con la licenza indicata in ciascuno, di norma Creative Commons Attribuzione 4.0.</p>'
      . '<div class="table-responsive"><table class="table table-sm mb-0"><caption class="visually-hidden">Catalogo dei dati</caption><thead><tr><th scope="col">Dati</th><th scope="col">Formati</th></tr></thead><tbody>' . $righe . '</tbody></table></div>';
  }

  /**
   * Accesso telematico e riutilizzo dei dati.
   */
  protected static function regolamenti(): string {
    $e = fn($s) => Html::escape((string) $s);
    return '<h2 class="h5">Accesso telematico e riutilizzo dei dati</h2>'
      . '<p>I documenti, le informazioni e i dati pubblicati in Amministrazione trasparente sono accessibili a chiunque, senza autenticazione né identificazione, e sono riutilizzabili citando la fonte e rispettandone l\'integrità (D.Lgs. 33/2013, artt. 3 e 7). Salvo diversa indicazione nel singolo documento, sono pubblicati con licenza <a href="https://creativecommons.org/licenses/by/4.0/deed.it" target="_blank">Creative Commons Attribuzione 4.0 Internazionale</a>; i dati pubblicati senza licenza sono comunque riutilizzabili in formato aperto (D.Lgs. 82/2005, art. 52, c. 2). Sono esclusi dal riutilizzo i dati personali, trattati nel rispetto del Regolamento (UE) 2016/679 (D.Lgs. 33/2013, art. 7-bis).</p>'
      . '<p>I dati in formato aperto sono elencati nel <a href="' . $e(self::pagina(self::CATALOGO)) . '">Catalogo dei dati, metadati e banche dati</a>.</p>'
      . (($note = self::piePagina('/note\\s+legali/i')) ? '<p class="mb-0">Le condizioni di utilizzo del sito sono nelle <a href="' . $e($note[1]) . '">' . $e($note[0]) . '</a>.</p>' : '');
  }

  /**
   * Obiettivi di accessibilità sulla piattaforma AGID.
   */
  protected static function accessibilita(): string {
    $e = fn($s) => Html::escape((string) $s);
    $ipa = strtolower(trim((string) (Helper::getDatiSedeLegale()['codice_ipa'] ?? '')));
    $html = '<h2 class="h5">Obiettivi di accessibilità</h2>'
      . '<p>Gli obiettivi di accessibilità degli strumenti informatici dell\'Istituto sono pubblicati ogni anno, entro il 31 marzo, sulla piattaforma dell\'Agenzia per l\'Italia digitale (D.L. 179/2012, art. 9, c. 7; L. 4/2004).</p>';
    if ($ipa !== '') {
      $html .= '<p><a class="btn btn-xs btn-primary my-2" href="' . $e('https://form.agid.gov.it/' . rawurlencode($ipa) . '/obiettivi') . '" target="_blank" title="Obiettivi di accessibilità dell\'Istituto sulla piattaforma AGID (nuova finestra)">Obiettivi di accessibilità – AGID</a></p>';
    }
    // Obiettivi degli anni precedenti (collegamenti alle pagine AGID di ciascun anno): restano
    // pubblicati cinque anni dal 1° gennaio successivo (D.Lgs. 33/2013, art. 8, c. 3).
    $precedenti = [];
    foreach (preg_split('/\R/', (string) \Drupal::config('custom_config_keryx.settings')->get('accessibilita_obiettivi_anni')) as $riga) {
      if (preg_match('#^\s*(\d{4})\s*\|\s*(https?://\S+)\s*$#', $riga, $m) && (int) $m[1] + 5 >= (int) date('Y')) {
        $precedenti[(int) $m[1]] = $m[2];
      }
    }
    if ($precedenti) {
      krsort($precedenti);
      $html .= '<p class="mb-1">Obiettivi degli anni precedenti:</p><ul>';
      foreach ($precedenti as $anno => $url) {
        $html .= '<li><a href="' . $e($url) . '" target="_blank" title="Obiettivi di accessibilità ' . $anno . ' sulla piattaforma AGID (nuova finestra)">Obiettivi di accessibilità ' . $anno . '</a></li>';
      }
      $html .= '</ul>';
    }
    if ($dichiarazione = self::piePagina('/dichiarazione\\s+di\\s+accessibilit/iu')) {
      $html .= '<p class="mb-0">La conformità del sito ai requisiti di accessibilità è descritta nella <a href="' . $e($dichiarazione[1]) . '">' . $e($dichiarazione[0]) . '</a> (L. 4/2004, art. 3-quater).</p>';
    }
    return $html;
  }

}
