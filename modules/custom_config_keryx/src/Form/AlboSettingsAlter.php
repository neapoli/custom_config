<?php

namespace Drupal\custom_config_keryx\Form;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Form\FormStateInterface;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Organigramma;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\PerlaPa;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\MancataProgrammazione;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Procedimenti;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Annualita;
use Drupal\custom_config_keryx\AmministrazioneTrasparente\Bilanci;
use Drupal\Core\Url;
use Drupal\user\Entity\Role;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Scheda "Albo online" della pagina delle impostazioni di keryx.
 *
 * keryx (Configurazione > Ouitoulía > Keryx - Banditore) prevede una scheda
 * "Albo online" vuota: qui la si riempie senza modificare keryx, con
 * - le regole di pubblicazione per tipologia (Regolamento dell'albo, art. 4);
 * - la durata della pubblicazione (art. 5);
 * - i ruoli dei responsabili della pubblicazione (albo storico e
 *   annullamento, artt. 8 e 9).
 *
 * Corregge anche il salvataggio di keryx, che scrive il valore di "Gestione
 * automatica dei tassi di assenza" nel codice AUSA, e il limite di 128
 * caratteri dei campi con i collegamenti al PTPCT dell'USR e a Perla PA.
 */
class AlboSettingsAlter {

  /**
   * Configurazione del sottomodulo.
   */
  const SETTINGS = 'custom_config_keryx.settings';

  /**
   * Vocabolario delle tipologie di documento.
   */
  const VOCABOLARIO = 'tipologia_documenti';

  /**
   * Permessi dei responsabili della pubblicazione, con la loro etichetta.
   */
  const PERMESSI = [
    'access albo storico' => 'Consultare l\'albo storico',
    'annulla atti albo' => 'Annullare atti dell\'Albo online',
  ];

  /**
   * Aggiunge i campi alla scheda "Albo online" del form di keryx.
   */
  public static function alter(array &$form, FormStateInterface $form_state): void {
    // Collegamenti esterni di keryx: il campo di testo ha il limite predefinito
    // di 128 caratteri e tronca senza avvisare gli indirizzi lunghi (es. la
    // pagina del PTPCT dell'USR). Si alza il limite e si controlla l'indirizzo.
    foreach (['usr_ptpct_url', 'perla_pa_url'] as $campo) {
      if (isset($form['at'][$campo])) {
        $form['at'][$campo]['#maxlength'] = 2048;
      }
    }
    $config = \Drupal::config(static::SETTINGS);
    $opzioni = static::tipologie();

    if (!isset($form['albo'])) {
      $form['albo'] = [
        '#type' => 'details',
        '#title' => t('Albo online'),
        '#group' => 'keryx',
      ];
    }
    $albo = &$form['albo'];
    $albo['#description'] = t('Impostazioni dell\'Albo online, secondo il Regolamento dell\'albo. Le regole si leggono anche nella <a href=":guida">Guida alla pubblicazione</a>, per chi pubblica.', [':guida' => Url::fromRoute('custom_config_keryx.guida')->toString()]);

    // Riquadri chiusi, con un riepilogo nel titolo: la scheda resta corta.
    $albo['regole'] = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Regole di pubblicazione per tipologia (art. 4)'),
      '#description' => t('Regole applicate al salvataggio dei documenti. Le tipologie non più presenti nel vocabolario vengono ignorate.'),
    ];
    $albo['regole']['tipologie_solo_at'] = [
      '#type' => 'checkboxes',
      '#title' => t('Solo in Amministrazione Trasparente'),
      '#description' => t('Un documento con queste tipologie deve indicare l\'obbligo di pubblicazione di Amministrazione Trasparente: non va all\'Albo online (es. determine a contrarre, contratti di appalto, bilanci, contrattazione integrativa, regolamenti).'),
      '#options' => $opzioni,
      '#default_value' => array_values(array_intersect($config->get('tipologie_solo_at') ?? [], $opzioni)),
    ];
    $albo['regole']['tipologie_non_pubblicabili'] = [
      '#type' => 'checkboxes',
      '#title' => t('Non pubblicabili'),
      '#description' => t('Documenti con dati personali che nessuna norma impone di pubblicare (es. contratti individuali e incarichi nominativi del personale): si possono salvare solo come non pubblicati e restano nell\'albo storico riservato.'),
      '#options' => $opzioni,
      '#default_value' => array_values(array_intersect($config->get('tipologie_non_pubblicabili') ?? [], $opzioni)),
    ];

    $albo['regole']['tipologie_bandi_concorso'] = [
      '#type' => 'checkboxes',
      '#title' => t('All\'albo e poi in "Bandi di concorso" per cinque anni'),
      '#description' => t('Solo per veri bandi di concorso per il reclutamento di personale (D.Lgs. 33/2013, art. 19; FAQ ANAC trasparenza 14.1-14.5): restano all\'Albo online per il periodo ordinario e poi passano in Amministrazione Trasparente, "Bandi di concorso", fino al 31 dicembre del quinto anno successivo (art. 8, c. 3). Le scuole di norma non ne bandiscono (delibera ANAC 430/2016, all. 2: l\'art. 19 non è tra gli obblighi delle scuole): non vanno qui gli avvisi di selezione per incarichi a personale interno o esterno (artt. 15 e 18), gli interpelli, i verbali, le graduatorie provvisorie e le graduatorie d\'istituto.'),
      '#options' => $opzioni,
      '#default_value' => array_values(array_intersect($config->get('tipologie_bandi_concorso') ?? [], $opzioni)),
    ];
    foreach (['tipologie_solo_at', 'tipologie_non_pubblicabili', 'tipologie_bandi_concorso'] as $chiave) {
      $elenco = $albo['regole'][$chiave];
      $scelte = count($elenco['#default_value']);
      $albo['regole'][$chiave . '_gruppo'] = [
        '#type' => 'details',
        '#open' => FALSE,
        '#title' => \Drupal::translation()->formatPlural($scelte, '@titolo (1 tipologia)', '@titolo (@count tipologie)', ['@titolo' => $elenco['#title']]),
        '#description' => $elenco['#description'],
        $chiave => ['#title_display' => 'invisible', '#description' => NULL] + $elenco,
      ];
      unset($albo['regole'][$chiave]);
    }

    $albo['durata'] = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Durata della pubblicazione (art. 5): ordinaria @o giorni, massima @m giorni', ['@o' => _custom_config_keryx_durata_ordinaria(), '@m' => _custom_config_keryx_durata_massima()]),
      '#description' => t('Giorni interi e consecutivi dal giorno successivo alla pubblicazione; se l\'ultimo giorno è festivo la scadenza slitta al primo giorno lavorativo. Si applicano agli atti pubblicati dal form, non a quelli migrati.'),
    ];
    $albo['durata']['durata_ordinaria'] = [
      '#type' => 'number',
      '#title' => t('Durata ordinaria, in giorni'),
      '#description' => t('Applicata quando l\'atto non ha una data di fine pubblicazione o ne ha una oltre la durata massima.'),
      '#min' => 1,
      '#required' => TRUE,
      '#default_value' => _custom_config_keryx_durata_ordinaria(),
    ];
    $albo['durata']['durata_massima'] = [
      '#type' => 'number',
      '#title' => t('Durata massima, in giorni'),
      '#description' => t('Una data di fine pubblicazione entro questo limite viene accettata così com\'è.'),
      '#min' => 1,
      '#required' => TRUE,
      '#default_value' => _custom_config_keryx_durata_massima(),
    ];

    $ruoli = [];
    foreach (Role::loadMultiple() as $ruolo) {
      if (!$ruolo->isAdmin() && !in_array($ruolo->id(), ['anonymous', 'authenticated'], TRUE)) {
        $ruoli[$ruolo->id()] = $ruolo->label();
      }
    }
    $albo['responsabili'] = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Responsabili della pubblicazione (artt. 8 e 9)'),
      '#description' => t('Ruoli che consultano l\'albo storico (atti scaduti e non pubblicabili, con dati personali) e che annullano gli atti. Gli altri ruoli, redazione compresa, non vedono gli atti non pubblicati. L\'amministratore ha già tutti i permessi.'),
      '#access' => \Drupal::currentUser()->hasPermission('administer permissions'),
    ];
    foreach (static::PERMESSI as $permesso => $etichetta) {
      $albo['responsabili'][static::chiave($permesso)] = [
        '#type' => 'checkboxes',
        '#title' => t($etichetta),
        '#options' => $ruoli,
        '#default_value' => array_keys(array_filter($ruoli, fn($id) => Role::load($id)->hasPermission($permesso), ARRAY_FILTER_USE_KEY)),
      ];
    }

    // Scheda Amministrazione Trasparente: organi e uffici dello schema ANAC art. 13.
    if (isset($form['at'])) {
      $strutture = \Drupal\custom_config_keryx\AmministrazioneTrasparente\Articolazione::opzioniStrutture();
      $form['at']['art13'] = [
        '#type' => 'details',
        '#open' => FALSE,
        '#title' => t('Articolazione degli uffici (schema ANAC art. 13)'),
        '#description' => t('Strutture organizzative da cui si ricavano la pagina "Articolazione degli uffici" e i dati CSV e JSON (delibera ANAC 495/2024). Se non si sceglie nulla: Consiglio di istituto, Giunta e Dirigenza come organi; strutture di tipo Dirigenza scolastica e Segreteria come uffici. Competenze: descrizione breve della struttura.'),
      ];
      foreach ([
        'art13_organi' => t('Organi di indirizzo e di amministrazione e gestione'),
        'art13_uffici' => t('Uffici'),
      ] as $chiave => $titolo) {
        $scelti = count($config->get($chiave) ?? []);
        $form['at']['art13'][$chiave . '_gruppo'] = [
          '#type' => 'details',
          '#open' => FALSE,
          '#title' => $scelti ? t('@titolo (@n selezionati)', ['@titolo' => $titolo, '@n' => $scelti]) : t('@titolo (scelta predefinita)', ['@titolo' => $titolo]),
        ];
        $form['at']['art13'][$chiave . '_gruppo'][$chiave] = [
          '#type' => 'checkboxes',
          '#title' => $titolo,
          '#title_display' => 'invisible',
          '#options' => $strutture,
          '#default_value' => $config->get($chiave) ?? [],
        ];
      }

      // Organigramma (art. 13, c. 1, lett. c): strutture mostrate nel grafico.
      $scelte = array_filter($config->get('organigramma_strutture') ?? []);
      $escluse = Organigramma::escluse();
      $form['at']['organigramma'] = [
        '#type' => 'details',
        '#open' => FALSE,
        '#title' => $scelte
          ? t('Organigramma (@n strutture selezionate)', ['@n' => count($scelte)])
          : t('Organigramma (tutte le strutture pubblicate)'),
        '#description' => t('Strutture organizzative mostrate nel grafico della pagina "Organigramma", collegate dal campo "Dipende da": in alto la dirigenza con ai lati gli organi collegiali, sotto le altre strutture. Se non si sceglie nulla compaiono tutte le strutture pubblicate; dopo una scelta, una nuova struttura compare solo quando viene selezionata qui.'),
      ];
      if ($escluse) {
        $form['at']['organigramma']['escluse'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['messages', 'messages--warning']],
          'testo' => ['#markup' => t('Strutture pubblicate non incluse nell\'organigramma: @elenco.', ['@elenco' => implode(', ', $escluse)])],
        ];
      }
      $form['at']['organigramma']['organigramma_strutture'] = [
        '#type' => 'checkboxes',
        '#title' => t('Strutture dell\'organigramma'),
        '#title_display' => 'invisible',
        '#options' => $strutture,
        '#default_value' => $config->get('organigramma_strutture') ?? [],
      ];

      // Consulenti e collaboratori: incarichi e attestazioni da PerlaPA.
      $form['at']['perlapa'] = static::perlaPa($config);

      // Bandi di gara: mancata redazione della programmazione (allegato I.5).
      $form['at']['mancata_programmazione'] = static::mancataProgrammazione();

      // Performance: premi per anno scolastico (art. 20).
      $form['at']['premi'] = static::premi($config);

      // Attività e procedimenti (art. 35).
      $form['at']['procedimenti'] = static::procedimenti($config, $strutture);

      // Sovvenzioni (artt. 26 e 27): anni confermati senza atti.
      $form['at']['annualita'] = static::annualita($config);

      // Bilanci (art. 29): entrate e spese per esercizio.
      $form['at']['bilanci'] = static::bilanci();

      // Organi e uffici previsti dalla norma che mancano tra le strutture organizzative.
      $mancanti = Organigramma::mancanti();
      if ($mancanti) {
        $voci = [];
        foreach ($mancanti as $titolo => $norma) {
          $voci[] = t('@titolo (@norma)', ['@titolo' => $titolo, '@norma' => $norma]);
        }
        $form['at']['strutture_mancanti'] = [
          '#type' => 'container',
          '#weight' => -10,
          '#attributes' => ['class' => ['messages', 'messages--warning']],
          'testo' => ['#markup' => t('Strutture organizzative non trovate (cercate per titolo tra quelle pubblicate), utili per l\'articolazione degli uffici e l\'organigramma:')],
          'elenco' => ['#theme' => 'item_list', '#items' => $voci],
          'crea' => [
            '#type' => 'link',
            '#title' => t('Crea struttura organizzativa'),
            '#url' => Url::fromRoute('node.add', ['node_type' => 'struttura_organizzativa']),
            '#attributes' => ['class' => ['button', 'button--small']],
          ],
        ];
      }
    }

    $form['#validate'][] = [static::class, 'validate'];
    // Dopo il salvataggio di keryx, per correggerne il codice AUSA.
    $form['#submit'][] = [static::class, 'submit'];
  }

  /**
   * Riquadro "Bandi di gara: mancata redazione della programmazione".
   */
  protected static function mancataProgrammazione(): array {
    $imp = MancataProgrammazione::impostazioni();
    $config = \Drupal::config(static::SETTINGS);
    $stato = \Drupal::state()->get(MancataProgrammazione::STATO) ?? [];
    $attivo = $imp['lavori'] || $imp['acquisti'];
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => $attivo ? t('Bandi di gara: mancata redazione della programmazione (attivo)') : t('Bandi di gara: mancata redazione della programmazione (non attivo)'),
      '#description' => t('Ogni anno, dal 10 gennaio, rigenera le comunicazioni di mancata redazione del programma triennale dei lavori pubblici (lavori da 150.000 euro) e degli acquisti di beni e servizi (da 140.000 euro), con la tabella delle annualità, e le pubblica nel documento della voce "Mancata redazione programmazione" (D.Lgs. 36/2023, art. 37, e allegato I.5, art. 5, c. 8, e art. 7, c. 4). Togliere la spunta nell\'anno in cui l\'Istituto redige il programma: in quel caso va pubblicato il programma. La comunicazione dei lavori va data anche alla Banca dati nazionale dei contratti pubblici.'),
    ];
    $riquadro['mancata_programmazione_lavori'] = [
      '#type' => 'checkbox',
      '#title' => t('Ogni anno: comunicazione di mancata redazione del programma dei lavori pubblici'),
      '#default_value' => $imp['lavori'],
    ];
    $riquadro['mancata_programmazione_acquisti'] = [
      '#type' => 'checkbox',
      '#title' => t('Ogni anno: comunicazione di mancata redazione del programma degli acquisti di beni e servizi'),
      '#default_value' => $imp['acquisti'],
    ];
    $riquadro['mancata_programmazione_dal'] = [
      '#type' => 'number',
      '#title' => t('Prima annualità della tabella'),
      '#min' => 2023,
      '#max' => 2100,
      '#default_value' => $imp['dal'],
    ];
    $riquadro['mancata_programmazione_ente'] = [
      '#type' => 'textfield',
      '#title' => t('Denominazione dell\'Istituto nelle comunicazioni'),
      '#description' => t('Vuoto: il nome del sito (@nome).', ['@nome' => \Drupal::config('system.site')->get('name')]),
      '#default_value' => $config->get('mancata_programmazione_ente') ?? '',
      '#maxlength' => 255,
    ];
    $riquadro['mancata_programmazione_genera'] = [
      '#type' => 'submit',
      '#value' => t('Rigenera ora fino all\'anno in corso'),
      '#submit' => [[static::class, 'generaMancataProgrammazione']],
      '#limit_validation_errors' => [],
    ];
    if ($stato) {
      $voci = [];
      if (!empty($stato['anno'])) {
        $voci[] = t('Comunicazioni aggiornate fino all\'annualità @anno (documento @nid).', ['@anno' => $stato['anno'], '@nid' => $stato['nid'] ?? '-']);
      }
      if (!empty($stato['errore'])) {
        $voci[] = t('Ultimo tentativo non riuscito il @data: @e', ['@data' => date('d/m/Y H:i', $stato['data']), '@e' => $stato['errore']]);
      }
      $riquadro['esito'] = ['#theme' => 'item_list', '#items' => $voci];
    }
    return $riquadro;
  }

  /**
   * Pulsante "Rigenera ora": comunicazioni fino all'anno in corso.
   */
  public static function generaMancataProgrammazione(array &$form, FormStateInterface $form_state): void {
    $esito = MancataProgrammazione::genera((int) date('Y'));
    $stato = \Drupal::state()->get(MancataProgrammazione::STATO) ?? [];
    \Drupal::messenger()->addMessage($esito, empty($stato['errore']) || ($stato['anno'] ?? 0) >= (int) date('Y') ? 'status' : 'error');
  }

  /**
   * Riquadro "Consulenti e collaboratori: PerlaPA e attestazioni".
   */
  protected static function perlaPa($config): array {
    $attivo = (bool) $config->get('perlapa_attestazioni');
    $ente = PerlaPa::codiceEnte();
    $esito = \Drupal::state()->get(PerlaPa::STATO);
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => $attivo ? t('Consulenti e collaboratori: PerlaPA e attestazioni (attivo)') : t('Consulenti e collaboratori: PerlaPA e attestazioni (non attivo)'),
      '#description' => t('Ogni giorno legge da PerlaPA gli incarichi di collaborazione e consulenza dell\'Istituto (codice ente @ente, dal collegamento Perla PA qui sopra) e crea o aggiorna un documento per incarico nella pagina "Consulenti e collaboratori", fino a tre anni dopo la cessazione (D.Lgs. 33/2013, art. 15, c. 4). Se in PerlaPA è indicata l\'attestazione dell\'insussistenza di conflitti di interesse, il documento ne riporta il testo e il PDF (D.Lgs. 165/2001, art. 53, c. 14). Un incarico tolto da PerlaPA rende il documento non pubblicato.', ['@ente' => $ente ?? t('non trovato')]),
    ];
    $riquadro['perlapa_attestazioni'] = [
      '#type' => 'checkbox',
      '#title' => t('Allinea ogni giorno con PerlaPA e genera le attestazioni'),
      '#default_value' => $attivo,
      '#disabled' => !$ente,
    ];
    $riquadro['perlapa_allinea'] = [
      '#type' => 'submit',
      '#value' => t('Allinea ora con PerlaPA'),
      '#submit' => [[static::class, 'allineaPerlaPa']],
      '#limit_validation_errors' => [],
      '#access' => (bool) $ente,
    ];
    // Un pulsante per anno: tutte le attestazioni PDF dell'anno in un ZIP con l'elenco CSV.
    $zip = [];
    foreach (PerlaPa::attestazioni() as $anno => $voci) {
      $zip[$anno] = [
        '#type' => 'link',
        '#title' => \Drupal::translation()->formatPlural(count($voci), 'Scarica ZIP @anno (1 attestazione)', 'Scarica ZIP @anno (@count attestazioni)', ['@anno' => $anno]),
        '#url' => Url::fromRoute('custom_config_keryx.perlapa_zip', ['anno' => $anno]),
        '#attributes' => ['class' => ['button', 'button--small']],
      ];
    }
    if ($zip) {
      $riquadro['perlapa_zip'] = [
        '#type' => 'fieldset',
        '#title' => t('Attestazioni per anno di conferimento'),
        '#description' => t('Scarica in un unico file ZIP i PDF delle attestazioni di insussistenza di conflitti di interesse dei documenti pubblicati, con l\'elenco degli incarichi in CSV: per l\'archivio o per i revisori dei conti.'),
        'pulsanti' => $zip,
      ];
    }
    if ($esito) {
      $anni = [];
      foreach ($esito['per_anno'] ?? [] as $anno => $n) {
        $anni[] = $anno . ': ' . $n;
      }
      $voci = [
        t('Ultimo allineamento: @data. Incarichi letti: @letti (per anno di conferimento: @anni). Documenti creati: @c, aggiornati: @a, non pubblicati: @np. Incarichi con attestazione: @att.', [
          '@data' => date('d/m/Y H:i', $esito['data']), '@letti' => $esito['letti'], '@anni' => implode(', ', $anni) ?: '-',
          '@c' => $esito['creati'], '@a' => $esito['aggiornati'], '@np' => $esito['non_pubblicati'], '@att' => $esito['attestazioni'],
        ]),
      ];
      $riquadro['esito'] = ['#theme' => 'item_list', '#items' => $voci];
      $avvisi = [];
      if (isset($esito['per_anno'][(int) date('Y')]) && $esito['per_anno'][(int) date('Y')] === 0) {
        $avvisi[] = t('Nessun incarico comunicato a PerlaPA per l\'anno @anno: gli incarichi vanno comunicati entro tre mesi dal conferimento (D.Lgs. 33/2013, art. 15, c. 4).', ['@anno' => date('Y')]);
      }
      foreach ($esito['errori'] ?? [] as $errore) {
        $avvisi[] = t('Errore: @e', ['@e' => $errore]);
      }
      foreach ($esito['doppioni'] ?? [] as $d) {
        $avvisi[] = t('Possibile doppione in PerlaPA: @d', ['@d' => $d]);
      }
      foreach ($esito['senza_attestazione'] ?? [] as $d) {
        $avvisi[] = t('Senza attestazione di insussistenza di conflitti di interesse in PerlaPA: @d', ['@d' => $d]);
      }
      if ($avvisi) {
        $riquadro['avvisi'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['messages', 'messages--warning']],
          'testo' => ['#markup' => t('Da verificare in PerlaPA:')],
          'elenco' => ['#theme' => 'item_list', '#items' => $avvisi],
        ];
      }
      // Curriculum vitae e dati sugli altri incarichi (art. 15, c. 1, lett. b e c): non sono
      // in PerlaPA, vanno caricati come allegati nei documenti degli incarichi.
      if (!empty($esito['senza_cv'])) {
        $riquadro['senza_cv'] = [
          '#type' => 'details',
          '#open' => FALSE,
          '#title' => \Drupal::translation()->formatPlural(count($esito['senza_cv']), 'Incarichi senza curriculum vitae e dichiarazione sugli altri incarichi (1)', 'Incarichi senza curriculum vitae e dichiarazione sugli altri incarichi (@count)'),
          'testo' => ['#markup' => '<p>' . t('PerlaPA non contiene il curriculum vitae né i dati sugli altri incarichi, cariche e attività professionali (D.Lgs. 33/2013, art. 15, c. 1, lett. b e c): vanno caricati come allegati nel documento di ciascun incarico. L\'allineamento con PerlaPA li conserva.') . '</p>'],
          'elenco' => ['#theme' => 'item_list', '#items' => $esito['senza_cv']],
        ];
      }
    }
    return $riquadro;
  }

  /**
   * Riquadro "Performance: premi (art. 20)".
   */
  protected static function premi($config): array {
    $righe = $config->get('premi_art20') ?? [];
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Performance: premi (art. 20) – @n anni scolastici', ['@n' => count($righe)]),
      '#description' => t('Dati delle pagine "Ammontare complessivo dei premi" e "Dati relativi ai premi" (D.Lgs. 33/2013, art. 20): per ogni anno scolastico le risorse previste (Fondo dell\'istituzione scolastica e altri compensi del MOF stanziati) e i premi effettivamente distribuiti al personale docente e ATA, al lordo dipendente, dai prospetti della scuola. Importi in euro, es. 71679,89. Gli importi si compilano da soli quando si pubblica il documento con la determinazione del MOF o con il prospetto dei premi distribuiti (lettura del PDF, solo nei campi vuoti); qui si inseriscono o correggono a mano se la lettura non riesce. Un valore inserito qui non viene sostituito dalla lettura: per rileggere il PDF svuotare il campo e salvare di nuovo il documento. Lasciare vuoto un dato non ancora disponibile; per togliere un anno svuotarne la riga. I documenti (determinazione del MOF, prospetti) si pubblicano come documenti con l\'obbligo "Ammontare complessivo dei premi".'),
    ];
    $riquadro['premi_usr_url'] = [
      '#type' => 'url',
      '#title' => t('Premi dei dirigenti scolastici: pagina dell\'Ufficio scolastico regionale'),
      '#description' => t('Sezione "Amministrazione trasparente – Performance" del sito dell\'USR, collegata nelle due pagine dei premi (delibera ANAC 430/2016, allegato 2: "Per i DS fare link ai siti USR").'),
      '#default_value' => $config->get('premi_usr_url') ?? '',
      '#maxlength' => 2048,
    ];
    $riquadro['premi_art20'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#header' => [t('Anno scolastico'), t('Risorse previste'), t('Distribuiti docenti'), t('Distribuiti ATA'), t('Nota (fonte)')],
    ];
    $f = fn($v) => $v === NULL || $v === '' ? '' : number_format((float) $v, 2, ',', '');
    foreach (array_merge($righe, [[], []]) as $i => $r) {
      $riquadro['premi_art20'][$i]['anno'] = ['#type' => 'textfield', '#size' => 10, '#maxlength' => 9, '#default_value' => $r['anno'] ?? '', '#attributes' => ['placeholder' => '2024/2025'], '#title' => t('Anno scolastico'), '#title_display' => 'invisible'];
      foreach (['previste' => t('Risorse previste'), 'docenti' => t('Distribuiti docenti'), 'ata' => t('Distribuiti ATA')] as $k => $titolo) {
        $riquadro['premi_art20'][$i][$k] = ['#type' => 'textfield', '#size' => 12, '#default_value' => $f($r[$k] ?? NULL), '#title' => $titolo, '#title_display' => 'invisible'];
      }
      $riquadro['premi_art20'][$i]['nota'] = ['#type' => 'textfield', '#size' => 40, '#maxlength' => 500, '#default_value' => $r['nota'] ?? '', '#title' => t('Nota'), '#title_display' => 'invisible'];
    }
    return $riquadro;
  }

  /**
   * Procedimenti avviati d'ufficio dal modulo: righe con il titolo, testi ripuliti.
   */
  protected static function procedimentiInterni(FormStateInterface $form_state): array {
    $righe = [];
    foreach ($form_state->getValue('procedimenti_interni') ?? [] as $r) {
      if (!is_array($r) || trim((string) ($r['titolo'] ?? '')) === '') {
        continue;
      }
      $riga = ['titolo' => trim($r['titolo'])];
      foreach (['descrizione', 'termine', 'avvio', 'norme', 'tutela'] as $k) {
        $riga[$k] = trim((string) ($r[$k] ?? ''));
      }
      $riga['struttura'] = (int) ($r['struttura'] ?? 0);
      $righe[] = $riga;
    }
    return $righe;
  }

  /**
   * Riquadro "Attività e procedimenti (art. 35)".
   */
  protected static function procedimenti($config, array $strutture): array {
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Attività e procedimenti (art. 35)'),
      '#description' => t('Tipologie di procedimento (D.Lgs. 33/2013, art. 35, c. 1). La tabella della pagina si compone da sola: i procedimenti a istanza di parte sono i Servizi con la casella "Procedimento amministrativo (Amministrazione trasparente)" spuntata (ufficio, termini, norme, silenzio-assenso e tutela si scrivono nella scheda del servizio); i procedimenti avviati d\'ufficio, che non sono servizi per il pubblico, si inseriscono qui sotto. Solo se non c\'è nessuno dei due la pagina mostra l\'elenco standard dei procedimenti di una scuola, con gli uffici scelti qui. Recapiti dell\'ufficio per le dichiarazioni sostitutive e l\'acquisizione d\'ufficio (art. 35, c. 3; D.P.R. 445/2000, artt. 43 e 72).'),
    ];
    $interni = array_values($config->get('procedimenti_interni') ?? []);
    $riquadro['procedimenti_interni'] = [
      '#type' => 'details',
      '#open' => FALSE,
      '#tree' => TRUE,
      '#title' => t('Procedimenti avviati d\'ufficio – @n', ['@n' => count($interni)]),
      '#description' => t('Procedimenti della scuola che non si chiedono con un\'istanza (organi collegiali, valutazione, personale, contabilità…): compaiono in fondo alla tabella, senza scheda di servizio. Per aggiungerne uno compilare il riquadro vuoto in fondo; per toglierlo svuotarne il titolo.'),
    ];
    foreach (array_merge($interni, [[]]) as $i => $r) {
      $riquadro['procedimenti_interni'][$i] = [
        '#type' => 'details',
        '#open' => empty($r),
        '#title' => $r['titolo'] ?? t('Nuovo procedimento'),
        'titolo' => ['#type' => 'textfield', '#title' => t('Procedimento'), '#default_value' => $r['titolo'] ?? '', '#maxlength' => 255],
        'descrizione' => ['#type' => 'textarea', '#rows' => 2, '#title' => t('Descrizione'), '#default_value' => $r['descrizione'] ?? ''],
        'struttura' => ['#type' => 'select', '#title' => t('Ufficio responsabile dell\'istruttoria'), '#options' => $strutture, '#empty_option' => t('- Dirigenza -'), '#default_value' => $r['struttura'] ?? ''],
        'termine' => ['#type' => 'textarea', '#rows' => 2, '#title' => t('Termine di conclusione'), '#default_value' => $r['termine'] ?? ''],
        'avvio' => ['#type' => 'textarea', '#rows' => 2, '#title' => t('Avvio e svolgimento'), '#default_value' => $r['avvio'] ?? ''],
        'norme' => ['#type' => 'textarea', '#rows' => 2, '#title' => t('Riferimenti normativi'), '#default_value' => $r['norme'] ?? ''],
        'tutela' => ['#type' => 'textarea', '#rows' => 2, '#title' => t('Strumenti di tutela'), '#default_value' => $r['tutela'] ?? ''],
      ];
    }
    $riquadro['procedimenti_strutture'] = ['#type' => 'fieldset', '#title' => t('Ufficio responsabile dell\'istruttoria per gruppo di procedimenti'), '#tree' => TRUE];
    $valori = $config->get('procedimenti_strutture') ?? [];
    foreach (Procedimenti::GRUPPI as $gruppo => [$nome]) {
      $predefinita = Procedimenti::strutturaGruppo($gruppo);
      $riquadro['procedimenti_strutture'][$gruppo] = [
        '#type' => 'select',
        '#title' => $nome,
        '#options' => $strutture,
        '#empty_option' => t('- Predefinita: @s -', ['@s' => $predefinita?->label() ?? t('nessuna')]),
        '#default_value' => $valori[$gruppo] ?? '',
      ];
    }
    $opzioni = array_map(fn($p) => $p[1], Procedimenti::elenco());
    $riquadro['procedimenti_esclusi'] = [
      '#type' => 'checkboxes',
      '#title' => t('Procedimenti non svolti dalla scuola (non mostrati)'),
      '#options' => $opzioni,
      '#default_value' => $config->get('procedimenti_esclusi') ?? [],
    ];
    $riquadro['procedimenti_potere_sostitutivo'] = [
      '#type' => 'textfield',
      '#title' => t('Titolare del potere sostitutivo per i procedimenti di cui è responsabile il Dirigente scolastico'),
      '#description' => t('Soggetto individuato dall\'Ufficio scolastico regionale (L. 241/1990, art. 2, c. 9-bis), es. "il Direttore generale dell\'Ufficio scolastico regionale per la Lombardia". Se vuoto: "il soggetto individuato dall\'Ufficio scolastico regionale".'),
      '#default_value' => $config->get('procedimenti_potere_sostitutivo') ?? '',
      '#maxlength' => 500,
    ];
    $riquadro['procedimenti_potere_sostitutivo_url'] = [
      '#type' => 'url',
      '#title' => t('Pagina di riferimento del titolare del potere sostitutivo (provvedimento di individuazione o recapiti)'),
      '#default_value' => $config->get('procedimenti_potere_sostitutivo_url') ?? '',
      '#maxlength' => 2048,
    ];
    $riquadro['accesso_civico_potere_sostitutivo'] = [
      '#type' => 'textfield',
      '#title' => t('Titolare del potere sostitutivo per l\'accesso civico semplice'),
      '#description' => t('Indicato nel Piano triennale dell\'USR (D.Lgs. 33/2013, art. 5; L. 241/1990, art. 2, c. 9-bis): per le scuole lombarde il Responsabile della prevenzione della corruzione e della trasparenza, Direttore generale dell\'USR (PTPCT 2025-2027). Se vuoto: il RPCT dell\'USR, con il collegamento al Piano.'),
      '#default_value' => $config->get('accesso_civico_potere_sostitutivo') ?? '',
      '#maxlength' => 500,
    ];
    $riquadro['accesso_civico_potere_sostitutivo_url'] = [
      '#type' => 'url',
      '#title' => t('Pagina di riferimento del titolare del potere sostitutivo per l\'accesso civico'),
      '#description' => t('Se vuota: la pagina del Piano triennale dell\'USR indicata nella scheda Amministrazione Trasparente.'),
      '#default_value' => $config->get('accesso_civico_potere_sostitutivo_url') ?? '',
      '#maxlength' => 2048,
    ];
    $riquadro['accessibilita_obiettivi_anni'] = [
      '#type' => 'textarea',
      '#title' => t('Obiettivi di accessibilità degli anni precedenti'),
      '#description' => t('Uno per riga, nella forma "anno|indirizzo", con l\'indirizzo della pagina AGID degli obiettivi di quell\'anno (form.agid.gov.it/view/…). Mostrati in "Obiettivi di accessibilità" per cinque anni dal 1° gennaio successivo (D.Lgs. 33/2013, art. 8, c. 3). Gli obiettivi dell\'anno in corso sono collegati in automatico dal codice IPA.'),
      '#default_value' => $config->get('accessibilita_obiettivi_anni') ?? '',
      '#rows' => 5,
    ];
    $riquadro['beni_immobili_proprietario'] = [
      '#type' => 'textfield',
      '#title' => t('Proprietario degli edifici dei plessi'),
      '#description' => t('Mostrato in "Patrimonio immobiliare" per gli immobili detenuti (D.Lgs. 33/2013, art. 30), per esempio "Comune di …". Se vuoto: "Ente locale competente (L. 23/1996, art. 3)".'),
      '#default_value' => $config->get('beni_immobili_proprietario') ?? '',
      '#maxlength' => 255,
    ];
    $riquadro['beni_immobili_titolo'] = [
      '#type' => 'textfield',
      '#title' => t('Titolo di detenzione degli edifici'),
      '#description' => t('Per esempio gli estremi della convenzione o del comodato con l\'ente proprietario. Se vuoto: "@t".', ['@t' => \Drupal\custom_config_keryx\AmministrazioneTrasparente\BeniImmobili::TITOLO]),
      '#default_value' => $config->get('beni_immobili_titolo') ?? '',
      '#maxlength' => 500,
    ];
    $riquadro['servizi_rete_rilevazione'] = [
      '#type' => 'textarea',
      '#title' => t('Servizi in rete: risultati della rilevazione della soddisfazione'),
      '#description' => t('Sintesi dei risultati, mostrata in "Servizi in rete" (D.Lgs. 82/2005, art. 7, c. 3). Se vuoto la pagina dice che la rilevazione non è ancora attiva.'),
      '#default_value' => $config->get('servizi_rete_rilevazione') ?? '',
      '#rows' => 3,
    ];
    $riquadro['servizi_rete_statistiche_url'] = [
      '#type' => 'url',
      '#title' => t('Servizi in rete: pagina pubblica delle statistiche di utilizzo del sito'),
      '#description' => t('Per esempio il cruscotto pubblico di Web Analytics Italia. Se vuoto la pagina dice che le statistiche non sono ancora disponibili.'),
      '#default_value' => $config->get('servizi_rete_statistiche_url') ?? '',
      '#maxlength' => 2048,
    ];
    $riquadro['dichiarazioni_strutture'] = [
      '#type' => 'checkboxes',
      '#title' => t('Uffici responsabili delle dichiarazioni sostitutive e dell\'acquisizione d\'ufficio dei dati'),
      '#description' => t('Mostrati nella pagina "Recapiti dell\'ufficio responsabile" al posto delle strutture di tipo Dirigenza scolastica. Se non si sceglie nulla resta l\'elenco di keryx.'),
      '#options' => $strutture,
      '#default_value' => $config->get('dichiarazioni_strutture') ?? [],
    ];
    return $riquadro;
  }

  /**
   * Riquadro "Situazione per annualità".
   */
  protected static function annualita($config): array {
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Sovvenzioni, contributi, sussidi: situazione per annualità'),
      '#description' => t('Per ogni anno degli ultimi cinque, le pagine mostrano i documenti pubblicati con quell\'obbligo oppure, se qui è confermato, la dichiarazione che non sono stati adottati atti. Senza documenti né conferma l\'anno risulta "Dato in corso di verifica". Confermare solo gli anni verificati con la segreteria.'),
      '#tree' => TRUE,
    ];
    $anni = Annualita::anni();
    foreach (Annualita::VOCI as $obbligo => [$titolo]) {
      $riquadro['annualita_nessun_atto'][$obbligo] = [
        '#type' => 'checkboxes',
        '#title' => t('@voce: anni senza atti', ['@voce' => $titolo]),
        '#options' => array_combine($anni, $anni),
        '#default_value' => Annualita::confermati($obbligo),
        // Caselle degli anni su una riga (non container-inline, che aggiunge ":" alle etichette).
        '#attributes' => ['style' => 'display:flex;flex-wrap:wrap;column-gap:2rem'],
      ];
    }
    return $riquadro;
  }

  /**
   * Riquadro "Bilanci (art. 29)".
   */
  protected static function bilanci(): array {
    $dati = Bilanci::dati();
    $riquadro = [
      '#type' => 'details',
      '#open' => FALSE,
      '#title' => t('Bilanci: entrate e spese per esercizio (art. 29) – @n esercizi', ['@n' => count($dati)]),
      '#description' => t('Dati delle pagine "Bilancio preventivo" e "Bilancio consuntivo" in forma sintetica, con grafico e download CSV/JSON (D.Lgs. 33/2013, art. 29, c. 1). Programma annuale: importi del Modello A. Conto consuntivo: programmazione definitiva, somme accertate/impegnate e riscosse/pagate del Modello H (conto finanziario). Le pagine mostrano gli esercizi ancora in pubblicazione (art. 8, c. 3). I PDF dei modelli si pubblicano come documenti con l\'obbligo "Bilancio preventivo" o "Bilancio consuntivo".'),
      '#tree' => TRUE,
    ];
    $riquadro['elenco'] = [
      '#type' => 'table',
      '#header' => [t('Esercizio'), t('Bilancio'), t('Fonte'), t('Voci'), t('Sulle pagine'), t('Elimina')],
      '#empty' => t('Nessun esercizio inserito.'),
    ];
    foreach ($dati as $d) {
      $chiave = $d['esercizio'] . '-' . $d['tipo'];
      $riquadro['elenco'][$chiave] = [
        'esercizio' => ['#markup' => (string) $d['esercizio']],
        'tipo' => ['#markup' => Bilanci::TIPI[$d['tipo']][2]],
        'fonte' => ['#markup' => $d['modello'] === 'manuale' ? t('inserito a mano (solo aggregati)') : t('Modello @m', ['@m' => $d['modello']])],
        'voci' => ['#markup' => (string) count($d['voci'])],
        'pubblicato' => ['#markup' => (int) $d['esercizio'] >= Bilanci::primoEsercizio($d['tipo']) ? t('sì') : t('no (oltre i cinque anni)')],
        'elimina' => ['#type' => 'checkbox', '#title' => t('Elimina @e @t', ['@e' => $d['esercizio'], '@t' => $d['tipo']]), '#title_display' => 'invisible'],
      ];
    }
    $riquadro['nuovo'] = [
      '#type' => 'fieldset',
      '#title' => t('Inserisci un esercizio (sostituisce i dati già presenti dello stesso esercizio e bilancio)'),
      '#description' => t('Importi degli aggregati in euro, es. 24080,67; lasciare vuoti quelli senza importo. Per il programma annuale compilare solo la prima colonna: il totale delle entrate deve essere uguale al totale delle spese (compresa la disponibilità da programmare Z). Le somme rimaste da riscuotere o da pagare si calcolano da sole.'),
    ];
    $riquadro['nuovo']['esercizio'] = ['#type' => 'number', '#title' => t('Esercizio finanziario'), '#min' => 2000, '#max' => (int) date('Y') + 1, '#size' => 6];
    $riquadro['nuovo']['tipo'] = [
      '#type' => 'radios',
      '#title' => t('Bilancio'),
      '#options' => ['preventivo' => t('Programma annuale (Modello A)'), 'consuntivo' => t('Conto consuntivo (Modello H)')],
      '#default_value' => 'preventivo',
    ];
    $riquadro['nuovo']['importi'] = [
      '#type' => 'table',
      '#header' => [t('Aggregato'), t('Previsto (A) / programmazione definitiva (H)'), t('Accertato / impegnato (solo H)'), t('Riscosso / pagato (solo H)')],
    ];
    foreach (Bilanci::AGGREGATI as $sezione => $aggregati) {
      foreach ($aggregati as $codice => $nome) {
        $riga = $sezione . '-' . $codice;
        $riquadro['nuovo']['importi'][$riga]['nome'] = ['#markup' => ($sezione === 'entrate' ? t('Entrate') : t('Spese')) . ' ' . $codice . ' – ' . $nome];
        foreach (['programmato' => t('Previsto o programmato'), 'accertato' => t('Accertato o impegnato'), 'riscosso' => t('Riscosso o pagato')] as $k => $titolo) {
          $riquadro['nuovo']['importi'][$riga][$k] = ['#type' => 'textfield', '#size' => 12, '#title' => t('@t: @a', ['@t' => $titolo, '@a' => $nome]), '#title_display' => 'invisible'];
        }
      }
    }
    return $riquadro;
  }

  /**
   * Esercizio inserito a mano nel riquadro Bilanci, o NULL se non compilato.
   */
  protected static function bilancioNuovo(FormStateInterface $form_state, bool $errori = FALSE): ?array {
    $nuovo = $form_state->getValue(['bilanci', 'nuovo']) ?? [];
    $esercizio = trim((string) ($nuovo['esercizio'] ?? ''));
    $tipo = $nuovo['tipo'] ?? 'preventivo';
    $voci = [];
    $compilati = 0;
    foreach ($nuovo['importi'] ?? [] as $riga => $valori) {
      [$sezione, $codice] = explode('-', $riga, 2);
      $voce = ['sezione' => $sezione, 'livello' => 1, 'codice' => $codice, 'descrizione' => Bilanci::AGGREGATI[$sezione][$codice], 'programmato' => NULL, 'accertato' => NULL, 'riscosso' => NULL, 'residuo' => NULL];
      foreach (['programmato', 'accertato', 'riscosso'] as $k) {
        $v = static::importo($valori[$k] ?? '');
        if (is_float($v) && is_nan($v)) {
          if ($errori) {
            $form_state->setErrorByName("bilanci][nuovo][importi][$riga][$k", t('Importo non valido: @a.', ['@a' => $valori[$k]]));
          }
          $v = NULL;
        }
        if ($v !== NULL) {
          $compilati++;
          if ($tipo === 'preventivo' && $k !== 'programmato' && $errori) {
            $form_state->setErrorByName("bilanci][nuovo][importi][$riga][$k", t('Per il programma annuale si compila solo la prima colonna.'));
          }
        }
        $voce[$k] = $v;
      }
      if ($tipo === 'consuntivo' && $voce['accertato'] !== NULL) {
        $voce['residuo'] = round($voce['accertato'] - ($voce['riscosso'] ?? 0), 2);
      }
      if ($tipo === 'preventivo') {
        $voce['accertato'] = $voce['riscosso'] = NULL;
      }
      $voci[] = $voce;
    }
    if ($esercizio === '' && !$compilati) {
      return NULL;
    }
    if ($errori) {
      if ($esercizio === '') {
        $form_state->setErrorByName('bilanci][nuovo][esercizio', t('Bilanci: indicare l\'esercizio finanziario degli importi inseriti.'));
      }
      elseif (!$compilati) {
        $form_state->setErrorByName('bilanci][nuovo][importi', t('Bilanci: inserire almeno un importo per l\'esercizio @e.', ['@e' => $esercizio]));
      }
      if ($tipo === 'preventivo' && $compilati) {
        $somma = fn($s) => round(array_sum(array_map(fn($v) => $v['programmato'] ?? 0, array_filter($voci, fn($v) => $v['sezione'] === $s))), 2);
        if ($somma('entrate') !== $somma('spese')) {
          $form_state->setErrorByName('bilanci][nuovo][importi', t('Programma annuale: il totale delle entrate (@e) è diverso dal totale delle spese (@s).', ['@e' => Bilanci::euro($somma('entrate')), '@s' => Bilanci::euro($somma('spese'))]));
        }
      }
    }
    return ['esercizio' => (int) $esercizio, 'tipo' => $tipo, 'modello' => 'manuale', 'voci' => $voci];
  }

  /**
   * Dati dei bilanci dopo il salvataggio: esercizi eliminati e inserito.
   */
  protected static function bilanciSalvati(FormStateInterface $form_state): array {
    $dati = \Drupal::config(static::SETTINGS)->get('bilanci_dati') ?? [];
    if (!$form_state->hasValue('bilanci')) {
      return $dati;
    }
    $elimina = array_keys(array_filter(array_map(fn($r) => $r['elimina'] ?? 0, $form_state->getValue(['bilanci', 'elenco']) ?: [])));
    $nuovo = static::bilancioNuovo($form_state);
    $dati = array_values(array_filter($dati, fn($d) => !in_array($d['esercizio'] . '-' . $d['tipo'], $elimina, TRUE)
      && !($nuovo && (int) $d['esercizio'] === $nuovo['esercizio'] && $d['tipo'] === $nuovo['tipo'])));
    if ($nuovo) {
      $dati[] = $nuovo;
    }
    usort($dati, fn($a, $b) => [$b['esercizio'], $a['tipo']] <=> [$a['esercizio'], $b['tipo']]);
    return $dati;
  }

  /**
   * Importo inserito (es. "71.679,89", "71679,89", "71679.89") come numero, o NULL.
   */
  protected static function importo($v): ?float {
    $v = trim(str_replace(['€', ' ', "\u{00A0}"], '', (string) $v));
    if ($v === '') {
      return NULL;
    }
    if (str_contains($v, ',')) {
      $v = str_replace(['.', ','], ['', '.'], $v);
    }
    return is_numeric($v) ? round((float) $v, 2) : NAN;
  }

  /**
   * Righe dei premi inserite nel form, valide e ordinate (dalla più recente).
   */
  protected static function righePremi(FormStateInterface $form_state, bool $errori = FALSE): array {
    $righe = [];
    foreach ($form_state->getValue('premi_art20') ?? [] as $i => $r) {
      $anno = trim((string) ($r['anno'] ?? ''));
      if ($anno === '' && trim(implode('', array_map('strval', $r))) === '') {
        continue;
      }
      $riga = ['anno' => $anno, 'nota' => trim((string) ($r['nota'] ?? ''))];
      if ($errori && (!preg_match('/^(\d{4})\/(\d{4})$/', $anno, $m) || (int) $m[2] !== (int) $m[1] + 1)) {
        $form_state->setErrorByName("premi_art20][$i][anno", t('Anno scolastico non valido: @a (es. 2024/2025).', ['@a' => $anno]));
      }
      foreach (['previste', 'docenti', 'ata'] as $k) {
        $riga[$k] = static::importo($r[$k] ?? '');
        if ($errori && is_float($riga[$k]) && is_nan($riga[$k])) {
          $form_state->setErrorByName("premi_art20][$i][$k", t('Importo non valido per l\'anno @a.', ['@a' => $anno]));
        }
      }
      $righe[] = ['anno' => $riga['anno'], 'previste' => $riga['previste'], 'docenti' => $riga['docenti'], 'ata' => $riga['ata'], 'nota' => $riga['nota']];
    }
    usort($righe, fn($a, $b) => strcmp($b['anno'], $a['anno']));
    return $righe;
  }

  /**
   * Pulsante "Allinea ora con PerlaPA".
   */
  public static function allineaPerlaPa(array &$form, FormStateInterface $form_state): void {
    try {
      $esito = PerlaPa::allinea();
      \Drupal::messenger()->addStatus(t('PerlaPA: @letti incarichi letti, @c documenti creati, @a aggiornati, @np non pubblicati.', [
        '@letti' => $esito['letti'], '@c' => $esito['creati'], '@a' => $esito['aggiornati'], '@np' => $esito['non_pubblicati'],
      ]));
      foreach ($esito['errori'] as $errore) {
        \Drupal::messenger()->addError($errore);
      }
    }
    catch (\Throwable $e) {
      \Drupal::messenger()->addError(t('PerlaPA: allineamento non riuscito: @msg', ['@msg' => $e->getMessage()]));
    }
    $form_state->setRebuild(FALSE);
  }

  /**
   * Validazione della scheda "Albo online".
   */
  public static function validate(array &$form, FormStateInterface $form_state): void {
    foreach (['usr_ptpct_url', 'perla_pa_url'] as $campo) {
      $url = trim((string) $form_state->getValue($campo));
      if ($url !== '' && !UrlHelper::isValid($url, TRUE)) {
        $form_state->setErrorByName($campo, t('Indirizzo non valido: inserire l\'indirizzo completo, che inizia con https://.'));
      }
    }
    if ($form_state->hasValue('premi_art20')) {
      $anni = array_column(static::righePremi($form_state, TRUE), 'anno');
      if (count($anni) !== count(array_unique($anni))) {
        $form_state->setErrorByName('premi_art20', t('Ogni anno scolastico va inserito una sola volta.'));
      }
    }
    if ($form_state->hasValue('bilanci')) {
      static::bilancioNuovo($form_state, TRUE);
    }
    $bandi = array_filter($form_state->getValue('tipologie_bandi_concorso') ?? []);
    $conflitto = array_intersect($bandi, array_merge(array_filter($form_state->getValue('tipologie_solo_at') ?? []), array_filter($form_state->getValue('tipologie_non_pubblicabili') ?? [])));
    if ($conflitto) {
      $form_state->setErrorByName('tipologie_bandi_concorso', t('Le tipologie di "Bandi di concorso" vanno all\'albo: non possono essere anche "solo in Amministrazione Trasparente" o "non pubblicabili": @tipologie.', ['@tipologie' => implode(', ', $conflitto)]));
    }
    $doppie = array_intersect(array_filter($form_state->getValue('tipologie_solo_at') ?? []), array_filter($form_state->getValue('tipologie_non_pubblicabili') ?? []));
    if ($doppie) {
      $form_state->setErrorByName('tipologie_non_pubblicabili', t('Una tipologia non può essere in entrambi gli elenchi: @tipologie.', ['@tipologie' => implode(', ', $doppie)]));
    }
    if ((int) $form_state->getValue('durata_massima') < (int) $form_state->getValue('durata_ordinaria')) {
      $form_state->setErrorByName('durata_massima', t('La durata massima non può essere inferiore alla durata ordinaria.'));
    }
  }

  /**
   * Salvataggio della scheda "Albo online" e correzione di keryx.settings.
   */
  public static function submit(array &$form, FormStateInterface $form_state): void {
    \Drupal::configFactory()->getEditable(static::SETTINGS)
      ->set('tipologie_solo_at', array_values(array_filter($form_state->getValue('tipologie_solo_at'))))
      ->set('tipologie_non_pubblicabili', array_values(array_filter($form_state->getValue('tipologie_non_pubblicabili'))))
      ->set('tipologie_bandi_concorso', array_values(array_filter($form_state->getValue('tipologie_bandi_concorso') ?? [])))
      ->set('durata_ordinaria', (int) $form_state->getValue('durata_ordinaria'))
      ->set('durata_massima', (int) $form_state->getValue('durata_massima'))
      ->set('art13_organi', array_map('intval', array_values(array_filter($form_state->getValue('art13_organi') ?? []))))
      ->set('art13_uffici', array_map('intval', array_values(array_filter($form_state->getValue('art13_uffici') ?? []))))
      ->set('organigramma_strutture', array_map('intval', array_values(array_filter($form_state->getValue('organigramma_strutture') ?? []))))
      ->set('perlapa_attestazioni', (bool) $form_state->getValue('perlapa_attestazioni'))
      ->set('mancata_programmazione_lavori', (bool) $form_state->getValue('mancata_programmazione_lavori'))
      ->set('mancata_programmazione_acquisti', (bool) $form_state->getValue('mancata_programmazione_acquisti'))
      ->set('mancata_programmazione_dal', (int) $form_state->getValue('mancata_programmazione_dal') ?: 2024)
      ->set('mancata_programmazione_ente', trim((string) $form_state->getValue('mancata_programmazione_ente')))
      ->set('premi_art20', $form_state->hasValue('premi_art20') ? static::righePremi($form_state) : (\Drupal::config(static::SETTINGS)->get('premi_art20') ?? []))
      ->set('premi_usr_url', trim((string) $form_state->getValue('premi_usr_url')))
      ->set('procedimenti_strutture', array_map('intval', array_filter($form_state->getValue('procedimenti_strutture') ?? [])))
      ->set('procedimenti_esclusi', array_values(array_filter($form_state->getValue('procedimenti_esclusi') ?? [])))
      ->set('procedimenti_interni', $form_state->hasValue('procedimenti_interni') ? static::procedimentiInterni($form_state) : (\Drupal::config(static::SETTINGS)->get('procedimenti_interni') ?? []))
      ->set('procedimenti_potere_sostitutivo', trim((string) $form_state->getValue('procedimenti_potere_sostitutivo')))
      ->set('procedimenti_potere_sostitutivo_url', trim((string) $form_state->getValue('procedimenti_potere_sostitutivo_url')))
      ->set('accesso_civico_potere_sostitutivo', trim((string) $form_state->getValue('accesso_civico_potere_sostitutivo')))
      ->set('accesso_civico_potere_sostitutivo_url', trim((string) $form_state->getValue('accesso_civico_potere_sostitutivo_url')))
      ->set('accessibilita_obiettivi_anni', trim((string) $form_state->getValue('accessibilita_obiettivi_anni')))
      ->set('beni_immobili_proprietario', trim((string) $form_state->getValue('beni_immobili_proprietario')))
      ->set('beni_immobili_titolo', trim((string) $form_state->getValue('beni_immobili_titolo')))
      ->set('servizi_rete_rilevazione', trim((string) $form_state->getValue('servizi_rete_rilevazione')))
      ->set('servizi_rete_statistiche_url', trim((string) $form_state->getValue('servizi_rete_statistiche_url')))
      ->set('dichiarazioni_strutture', array_map('intval', array_values(array_filter($form_state->getValue('dichiarazioni_strutture') ?? []))))
      ->set('bilanci_dati', static::bilanciSalvati($form_state))
      ->set('annualita_nessun_atto', array_filter(array_map(fn($anni) => array_map('intval', array_values(array_filter($anni ?? []))), $form_state->getValue(['annualita', 'annualita_nessun_atto']) ?? $form_state->getValue('annualita_nessun_atto') ?? [])))
      ->save();

    // keryx salva "tassi_assenza_trimestrali_auto" al posto del codice AUSA
    // e non salva il flag: si rimettono i due valori al loro posto.
    \Drupal::configFactory()->getEditable('keryx.settings')
      ->set('codice_ausa', trim((string) $form_state->getValue('codice_ausa')))
      ->set('tassi_assenza_trimestrali_auto', (int) $form_state->getValue('tassi_assenza_trimestrali_auto'))
      ->save();

    if (isset($form['albo']['responsabili']) && $form['albo']['responsabili']['#access']) {
      foreach (array_keys(static::PERMESSI) as $permesso) {
        $scelti = array_filter($form_state->getValue(static::chiave($permesso)) ?? []);
        foreach (array_keys($form['albo']['responsabili'][static::chiave($permesso)]['#options']) as $ruolo) {
          isset($scelti[$ruolo])
            ? user_role_grant_permissions($ruolo, [$permesso])
            : user_role_revoke_permissions($ruolo, [$permesso]);
        }
      }
    }
  }

  /**
   * Vecchia pagina delle regole: rimanda alla scheda di keryx.
   */
  public static function redirect(): RedirectResponse {
    return new RedirectResponse(Url::fromRoute('keryx.settings')->toString());
  }

  /**
   * Nomi delle tipologie di documento, indicizzati per nome.
   *
   * Le tipologie sono salvate per nome: gli ID dei termini cambiano da un
   * sito all'altro, i nomi della distribuzione no.
   */
  public static function tipologie(): array {
    $nomi = \Drupal::database()->select('taxonomy_term_field_data', 't')
      ->fields('t', ['name'])
      ->condition('t.vid', static::VOCABOLARIO)
      ->orderBy('t.name')
      ->execute()
      ->fetchCol();
    return $nomi ? array_combine($nomi, $nomi) : [];
  }

  /**
   * Nome dell'elemento del form per un permesso.
   */
  protected static function chiave(string $permesso): string {
    return 'ruoli_' . str_replace(' ', '_', $permesso);
  }

}
