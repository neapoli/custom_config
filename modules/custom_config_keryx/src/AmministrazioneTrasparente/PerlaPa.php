<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Dompdf\Dompdf;
use Dompdf\Options;
use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Consulenti e collaboratori: incarichi comunicati a PerlaPA e attestazioni.
 *
 * Norme:
 * - D.Lgs. 33/2013, art. 15: estremi dell'atto, CV, altri incarichi, compenso;
 *   pubblicazione entro tre mesi dal conferimento e per i tre anni successivi
 *   alla cessazione (c. 4);
 * - D.Lgs. 165/2001, art. 53, c. 14: comunicazione al Dipartimento della
 *   Funzione pubblica (PerlaPA) e attestazione dell'avvenuta verifica
 *   dell'insussistenza di situazioni, anche potenziali, di conflitto di
 *   interesse;
 * - D.L. 19/2026, art. 8, c. 3 (L. 50/2026) e D.Lgs. 33/2013, art. 9-bis: chi
 *   trasmette i dati a PerlaPA assolve l'art. 15 con il collegamento alla banca
 *   dati (i pulsanti PerlaPA di keryx nella pagina dell'obbligo 9448).
 *
 * PerlaPA registra il flag dell'attestazione ma non pubblica il documento:
 * per ogni incarico ancora nel periodo di pubblicazione si crea un documento
 * keryx con obbligo 9448 (la tabella di keryx mostra protocollo, date e
 * compenso), con il testo dell'attestazione e il PDF allegato se il flag è
 * attivo. Chiave: idIncarico di PerlaPA, nel campo "Codice identificativo".
 * Oblio = fine dell'incarico + 3 anni. Un incarico tolto da PerlaPA non si
 * cancella: il documento va non pubblicato.
 */
class PerlaPa {

  /**
   * API pubblica del portale "Consulenti pubblici" (Dipartimento della Funzione pubblica).
   */
  const API = 'https://adp-api.perlapa.gov.it/api/public/incarichi/incarichiConsulente';

  /**
   * Obbligo keryx "Consulenti e collaboratori".
   */
  const OBBLIGO = 9448;

  /**
   * Prefisso del codice identificativo dei documenti gestiti da qui.
   */
  const PREFISSO = 'perlapa:';

  /**
   * Anni di pubblicazione dopo la cessazione (art. 15, c. 4).
   */
  const ANNI_DOPO_CESSAZIONE = 3;

  /**
   * Anni di conferimento letti da PerlaPA (l'anno in corso e i precedenti).
   */
  const ANNI_DA_LEGGERE = 6;

  /**
   * Chiave di stato con l'esito dell'ultimo allineamento.
   */
  const STATO = 'custom_config_keryx.perlapa_esito';

  /**
   * Codice ente PerlaPA, dal collegamento PerlaPA delle impostazioni di keryx.
   */
  public static function codiceEnte(): ?string {
    $url = (string) \Drupal::config('keryx.settings')->get('perla_pa_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $codice = trim((string) ($query['ente'] ?? ''));
    return preg_match('/^[A-Z0-9]{5,30}$/', $codice) ? $codice : NULL;
  }

  /**
   * Incarichi di consulenza e collaborazione di un anno di conferimento.
   *
   * @return array
   *   Righe dell'API (array associativi).
   */
  public static function incarichi(string $ente, int $anno): array {
    $righe = [];
    $pagina = 1;
    do {
      $risposta = \Drupal::httpClient()->request('GET', self::API, [
        'query' => [
          'AnnoConferimento' => $anno,
          'CodiceUnivocoPa' => $ente,
          'PageNumber' => $pagina,
          'PageSize' => 100,
          'OrderBy' => 'DataCreazione',
          'Ascending' => 'true',
        ],
        'headers' => ['Accept' => 'application/json'],
        'timeout' => 30,
        'connect_timeout' => 10,
      ]);
      $dati = json_decode((string) $risposta->getBody(), TRUE);
      if (!is_array($dati)) {
        throw new \RuntimeException("Risposta PerlaPA non valida per l'anno $anno.");
      }
      $paginazione = json_decode($risposta->getHeaderLine('Pagination'), TRUE) ?: [];
      $righe = array_merge($righe, $dati);
      $pagina++;
    } while ($dati && $pagina <= (int) ($paginazione['totalPages'] ?? 1) && $pagina <= 50);
    return $righe;
  }

  /**
   * Allinea i documenti keryx con PerlaPA.
   *
   * @return array
   *   Esito: conteggi, avvisi ed errori (salvato anche nello stato).
   */
  public static function allinea(): array {
    $esito = [
      'data' => \Drupal::time()->getRequestTime(),
      'letti' => 0, 'creati' => 0, 'aggiornati' => 0, 'invariati' => 0, 'non_pubblicati' => 0, 'attestazioni' => 0,
      'per_anno' => [], 'senza_attestazione' => [], 'senza_cv' => [], 'doppioni' => [], 'errori' => [],
    ];
    $ente = self::codiceEnte();
    if (!$ente) {
      $esito['errori'][] = 'Codice ente PerlaPA non trovato nel collegamento Perla PA delle impostazioni di keryx.';
      \Drupal::state()->set(self::STATO, $esito);
      return $esito;
    }

    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'documento')
      ->condition('field_codice_identificativo', self::PREFISSO, 'STARTS_WITH')
      ->execute();
    $esistenti = [];
    foreach ($storage->loadMultiple($ids) as $nodo) {
      $esistenti[substr($nodo->get('field_codice_identificativo')->value, strlen(self::PREFISSO))] = $nodo;
    }

    $oggi = new DrupalDateTime('today', 'UTC');
    $visti = [];
    $anniLetti = [];
    $annoCorrente = (int) date('Y');
    for ($anno = $annoCorrente; $anno > $annoCorrente - self::ANNI_DA_LEGGERE; $anno--) {
      try {
        $righe = self::incarichi($ente, $anno);
      }
      catch (\Throwable $e) {
        $esito['errori'][] = "Anno $anno: " . $e->getMessage();
        continue;
      }
      $anniLetti[$anno] = TRUE;
      $esito['per_anno'][$anno] = count($righe);
      $esito['letti'] += count($righe);
      $chiavi = [];
      foreach ($righe as $r) {
        $id = (string) ($r['idIncarico'] ?? '');
        if ($id === '' || !empty($r['anonimizzato'])) {
          continue;
        }
        $visti[$id] = TRUE;
        $percettore = self::nome((string) $r['soggettoPercettore']);
        $inizio = self::data($r['dataInizio'] ?? NULL);
        $fine = self::data($r['dataFine'] ?? NULL);
        $flag = !empty($r['attestazioneMancanzaConflittoDiInteressi']);
        if (!$flag) {
          $esito['senza_attestazione'][] = "$anno: $percettore ({$r['estremiIncarico']})";
        }
        $chiave = mb_strtolower($percettore) . '|' . ($inizio?->format('Y-m-d') ?? '');
        if (isset($chiavi[$chiave])) {
          $esito['doppioni'][] = "$anno: $percettore, inizio " . ($inizio?->format('d/m/Y') ?? '?') . " ({$chiavi[$chiave]} / {$r['estremiIncarico']})";
        }
        $chiavi[$chiave] = $r['estremiIncarico'];

        // Periodo di pubblicazione: fino a 3 anni dopo la cessazione.
        $base = $fine ?? $inizio ?? self::data($r['dataConferimento'] ?? NULL);
        $oblio = $base ? (clone $base)->modify('+' . self::ANNI_DOPO_CESSAZIONE . ' years') : NULL;
        $inPeriodo = !$oblio || $oblio > $oggi;
        $nodo = $esistenti[$id] ?? NULL;
        if (!$nodo && !$inPeriodo) {
          continue;
        }
        [$risultato, $salvato] = self::salva($nodo, $r, $percettore, $inizio, $fine, $oblio, $flag);
        $esito[$risultato]++;
        if ($inPeriodo && !self::altriAllegati($salvato)) {
          $esito['senza_cv'][] = "$anno: $percettore ({$r['estremiIncarico']})";
        }
        if ($flag) {
          $esito['attestazioni']++;
        }
      }
    }

    // Incarichi tolti da PerlaPA (solo negli anni letti senza errori): non pubblicati.
    foreach ($esistenti as $id => $nodo) {
      // Anno di conferimento = data di creazione del documento.
      $anno = (int) date('Y', $nodo->getCreatedTime());
      if (!isset($visti[$id]) && $nodo->isPublished() && ($anniLetti[$anno] ?? FALSE)) {
        $nodo->setUnpublished();
        $nodo->setNewRevision(TRUE);
        $nodo->setRevisionLogMessage('PerlaPA: incarico non più presente nella banca dati.');
        $nodo->save();
        $esito['non_pubblicati']++;
      }
    }

    \Drupal::state()->set(self::STATO, $esito);
    \Drupal::logger('custom_config_keryx')->notice('PerlaPA: @letti incarichi letti, @creati documenti creati, @aggiornati aggiornati, @np non pubblicati.', [
      '@letti' => $esito['letti'], '@creati' => $esito['creati'], '@aggiornati' => $esito['aggiornati'], '@np' => $esito['non_pubblicati'],
    ]);
    return $esito;
  }

  /**
   * Attestazioni PDF dei documenti pubblicati, per anno di conferimento.
   *
   * L'anno è quello della cartella del PDF (attestazioni/<anno>/), cioè
   * l'annoConferimento di PerlaPA. I documenti non pubblicati (incarichi tolti
   * da PerlaPA) sono esclusi.
   *
   * @return array
   *   [anno => [['file' => FileInterface, 'nodo' => NodeInterface], ...]],
   *   dall'anno più recente.
   */
  public static function attestazioni(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'documento')
      ->condition('status', 1)
      ->condition('field_codice_identificativo', self::PREFISSO, 'STARTS_WITH')
      ->exists('field_allegati')
      ->sort('title')
      ->execute();
    $perAnno = [];
    foreach ($storage->loadMultiple($ids) as $nodo) {
      $file = $nodo->get('field_allegati')->entity;
      if ($file instanceof FileInterface && preg_match('#/attestazioni/(\d{4})/#', $file->getFileUri(), $m)) {
        $perAnno[(int) $m[1]][] = ['file' => $file, 'nodo' => $nodo];
      }
    }
    krsort($perAnno);
    return $perAnno;
  }

  /**
   * ZIP delle attestazioni di un anno, con l'elenco in CSV.
   *
   * @return string|null
   *   Percorso reale del file ZIP temporaneo (da cancellare dopo l'invio), o
   *   NULL se l'anno non ha attestazioni.
   */
  public static function zip(int $anno): ?string {
    $voci = self::attestazioni()[$anno] ?? [];
    if (!$voci) {
      return NULL;
    }
    $fs = \Drupal::service('file_system');
    $percorso = $fs->realpath($fs->tempnam('temporary://', 'perlapa_'));
    $zip = new \ZipArchive();
    if (!$percorso || $zip->open($percorso, \ZipArchive::OVERWRITE) !== TRUE) {
      throw new \RuntimeException('Impossibile creare il file ZIP delle attestazioni.');
    }
    $data = fn($nodo, $campo) => $nodo->get($campo)->value ? date('d/m/Y', strtotime($nodo->get($campo)->value)) : '';
    $csv = fopen('php://temp', 'w+');
    fputcsv($csv, ['Soggetto percettore', 'Ragione dell\'incarico', 'Estremi dell\'atto', 'Inizio', 'Fine', 'Compenso lordo', 'File', 'Pagina'], ';');
    foreach ($voci as ['file' => $file, 'nodo' => $nodo]) {
      $reale = $fs->realpath($file->getFileUri());
      if (!$reale || !is_file($reale)) {
        continue;
      }
      $zip->addFile($reale, $file->getFilename());
      [$percettore, $ragione] = array_pad(explode(' – ', $nodo->label(), 2), 2, '');
      $importo = $nodo->get('field_importo')->value;
      fputcsv($csv, [
        $percettore,
        $ragione,
        $nodo->get('field_protocollo')->value,
        $data($nodo, 'field_data_inizio'),
        $data($nodo, 'field_data_fine'),
        $importo !== NULL ? number_format((float) $importo, 2, ',', '.') : '',
        $file->getFilename(),
        $nodo->toUrl('canonical', ['absolute' => TRUE])->toString(),
      ], ';');
    }
    rewind($csv);
    $zip->addFromString('elenco-attestazioni-' . $anno . '.csv', "\xEF\xBB\xBF" . stream_get_contents($csv));
    fclose($csv);
    $zip->close();
    return $percorso;
  }

  /**
   * Crea o aggiorna il documento di un incarico.
   *
   * Gestisce solo il PDF dell'attestazione tra gli allegati: curriculum vitae e
   * dichiarazione sugli altri incarichi (art. 15, c. 1, lett. b e c, D.Lgs.
   * 33/2013), che PerlaPA non contiene e la segreteria carica nel documento,
   * restano.
   *
   * @return array
   *   ['creati'|'aggiornati'|'invariati', documento].
   */
  protected static function salva(?NodeInterface $nodo, array $r, string $percettore, ?DrupalDateTime $inizio, ?DrupalDateTime $fine, ?DrupalDateTime $oblio, bool $flag): array {
    $estremi = trim((string) $r['estremiIncarico']);
    $ragione = trim((string) $r['ragioneIncarico']);
    $compenso = isset($r['compenso']) ? (float) $r['compenso'] : NULL;
    $conferimento = self::data($r['dataConferimento'] ?? NULL);
    $formato = DateTimeItemInterface::DATETIME_STORAGE_FORMAT;

    $valori = [
      'title' => mb_substr($percettore . ' – ' . self::ragione($ragione), 0, 255),
      'field_abstract' => mb_substr('Incarico di collaborazione o consulenza a ' . $percettore . ': ' . self::ragione($ragione) . '. Estremi dell\'atto: ' . $estremi . '.', 0, 1000),
      'body' => ['value' => self::corpo($r, $percettore, $inizio, $fine, $compenso, $flag, $nodo ? self::altriAllegati($nodo) : []), 'format' => 'bootstrap_italia_2'],
      'field_protocollo' => mb_substr($estremi, 0, 255),
      'field_data_inizio' => $inizio?->format($formato),
      'field_data_fine' => $fine?->format($formato),
      'field_importo' => $compenso,
      'field_data_oblio' => $oblio?->format($formato),
    ];

    $nuovo = !$nodo;
    if ($nuovo) {
      $struttura = self::dirigenza();
      $nodo = \Drupal::entityTypeManager()->getStorage('node')->create([
        'type' => 'documento',
        'uid' => 1,
        'status' => 1,
        'created' => $conferimento?->getTimestamp() ?? \Drupal::time()->getRequestTime(),
        'field_codice_identificativo' => self::PREFISSO . $r['idIncarico'],
        'field_obbligo_di_pubblicazione' => self::OBBLIGO,
        'field_tipologia_documento' => self::termine('tipologia_documenti', 'Dati di trasparenza'),
        'field_argomenti' => self::termine('argomenti', 'Amministrazione Trasparente'),
        'field_tipologia_licenza' => self::termine('tipologia_licenze', 'Creative Commons Attribuzione 4.0 Italia'),
        'field_struttura_responsabile' => $struttura?->id(),
      ]);
    }

    $cambiati = [];
    foreach ($valori as $campo => $valore) {
      $attuale = $campo === 'body' ? $nodo->get('body')->value : $nodo->get($campo)->value;
      $nuovoValore = $campo === 'body' ? $valore['value'] : $valore;
      if ($campo === 'field_importo') {
        $diverso = $attuale === NULL ? $nuovoValore !== NULL : abs((float) $attuale - (float) $nuovoValore) > 0.001;
      }
      else {
        $diverso = (string) $attuale !== (string) $nuovoValore;
      }
      if ($nuovo || $diverso) {
        $nodo->set($campo, $valore);
        $cambiati[] = $campo;
      }
    }

    // Attestazione PDF: solo con il flag; rigenerata se cambiano percettore o estremi.
    // Gli altri allegati (CV, dichiarazioni) restano; l'attestazione è sempre la prima.
    $nomeFile = self::nomeFile($r, $percettore);
    $allegato = self::attestazione($nodo);
    $altri = array_values(array_filter($nodo->get('field_allegati')->getValue(), fn($v) => !$allegato || (int) $v['target_id'] !== (int) $allegato->id()));
    if ($flag && (!$allegato || $allegato->getFilename() !== $nomeFile)) {
      $file = self::pdf($r, $percettore, $nomeFile);
      $nodo->set('field_allegati', array_merge([['target_id' => $file->id(), 'description' => 'Attestazione di insussistenza di situazioni di conflitto di interesse (PDF)', 'display' => 1]], $altri));
      $cambiati[] = 'field_allegati';
    }
    elseif (!$flag && $allegato) {
      $nodo->set('field_allegati', $altri);
      $cambiati[] = 'field_allegati';
    }
    // Incarico tornato in PerlaPA: di nuovo pubblicato.
    if (!$nuovo && !$nodo->isPublished() && str_starts_with((string) $nodo->getRevisionLogMessage(), 'PerlaPA: incarico non più presente')) {
      $nodo->setPublished();
      $cambiati[] = 'status';
    }

    if (!$cambiati) {
      return ['invariati', $nodo];
    }
    $nodo->setNewRevision(TRUE);
    $nodo->setRevisionUserId(1);
    $nodo->setRevisionLogMessage('PerlaPA: ' . ($nuovo ? 'incarico importato' : 'aggiornati ' . implode(', ', $cambiati)) . '.');
    $nodo->save();
    // L'oblio predefinito del documento (+10 anni) va sostituito anche se vuoto.
    if ($nuovo && !$oblio) {
      $nodo->set('field_data_oblio', NULL)->save();
    }
    return [$nuovo ? 'creati' : 'aggiornati', $nodo];
  }

  /**
   * PDF dell'attestazione tra gli allegati del documento, se c'è.
   */
  protected static function attestazione(NodeInterface $nodo): ?FileInterface {
    foreach ($nodo->get('field_allegati')->referencedEntities() as $file) {
      if ($file instanceof FileInterface && str_contains($file->getFileUri(), '/attestazioni/')) {
        return $file;
      }
    }
    return NULL;
  }

  /**
   * Allegati diversi dall'attestazione (curriculum vitae, dichiarazioni).
   *
   * @return \Drupal\file\FileInterface[]
   */
  public static function altriAllegati(NodeInterface $nodo): array {
    return array_values(array_filter($nodo->get('field_allegati')->referencedEntities(), fn($f) => $f instanceof FileInterface && !str_contains($f->getFileUri(), '/attestazioni/')));
  }

  /**
   * Testo HTML del documento: dati dell'incarico e attestazione.
   */
  protected static function corpo(array $r, string $percettore, ?DrupalDateTime $inizio, ?DrupalDateTime $fine, ?float $compenso, bool $flag, array $altri = []): string {
    $e = fn($s) => Html::escape((string) $s);
    $righe = [
      'Soggetto percettore' => $percettore,
      'Estremi dell\'atto di conferimento' => $r['estremiIncarico'] ?? '',
      'Ragione dell\'incarico' => $r['ragioneIncarico'] ?? '',
      'Data di conferimento' => self::data($r['dataConferimento'] ?? NULL)?->format('d/m/Y') ?? '',
      'Periodo' => ($inizio?->format('d/m/Y') ?? '') . ($fine ? ' – ' . $fine->format('d/m/Y') : ''),
      'Compenso lordo' => $compenso !== NULL ? '€ ' . number_format($compenso, 2, ',', '.') : '',
      'Ammontare erogato' => isset($r['ammontareErogato']) ? '€ ' . number_format((float) $r['ammontareErogato'], 2, ',', '.') : '',
      'Componenti variabili del compenso' => !empty($r['componenteVariabileCompenso']) ? 'Sì' : 'No',
    ];
    $html = '<p>Incarico di collaborazione o consulenza comunicato alla banca dati PerlaPA del Dipartimento della Funzione pubblica (art. 53, c. 14, D.Lgs. 165/2001; art. 15 D.Lgs. 33/2013).</p>'
      . '<table class="table"><caption>Dati dell\'incarico</caption><tbody>';
    foreach (array_filter($righe, fn($v) => $v !== '') as $etichetta => $valore) {
      $html .= '<tr><th scope="row">' . $e($etichetta) . '</th><td>' . $e($valore) . '</td></tr>';
    }
    $html .= '</tbody></table>';
    $url = (string) \Drupal::config('keryx.settings')->get('perla_pa_url');
    if ($url) {
      $html .= '<p>Gli stessi dati sono nella <a href="' . $e($url . '&tipologiasoggetto=CCE&anno=' . ($r['annoConferimento'] ?? '')) . '">banca dati PerlaPA</a> (D.Lgs. 33/2013, art. 9-bis e allegato B).</p>';
    }
    // PerlaPA non contiene curriculum vitae e dati sugli altri incarichi: si pubblicano
    // come allegati del documento.
    $html .= '<h2 class="h5">Curriculum vitae e altri incarichi</h2>';
    $html .= $altri
      ? '<p>Il curriculum vitae e i dati sullo svolgimento di incarichi, sulla titolarità di cariche in enti di diritto privato regolati o finanziati dalla pubblica amministrazione o sullo svolgimento di attività professionali (art. 15, c. 1, lett. b e c, D.Lgs. 33/2013) sono negli allegati.</p>'
      : '<p>Il curriculum vitae e i dati sugli altri incarichi, cariche e attività professionali (art. 15, c. 1, lett. b e c, D.Lgs. 33/2013) non sono ancora pubblicati.</p>';
    if ($flag) {
      $html .= '<h2 class="h5">Attestazione di insussistenza di situazioni di conflitto di interesse</h2>' . self::testoAttestazione($r, $percettore, TRUE);
    }
    return $html;
  }

  /**
   * Testo dell'attestazione (HTML), uguale nella pagina e nel PDF.
   */
  protected static function testoAttestazione(array $r, string $percettore, bool $web): string {
    $e = fn($s) => Html::escape((string) $s);
    $dirigente = self::dirigenza()?->get('field_persona_responsabile')->entity?->label() ?? '';
    return '<p>Con riferimento alla dichiarazione resa da <strong>' . $e($percettore) . '</strong>, relativa all\'incarico ' . $e($r['estremiIncarico'] ?? '') . ' (' . $e($r['ragioneIncarico'] ?? '') . '),</p>'
      . '<p' . ($web ? '' : ' class="centro"') . '><strong>SI ATTESTA</strong></p>'
      . '<p>l\'avvenuta verifica dell\'insussistenza di situazioni, anche potenziali, di conflitto di interesse (art. 53, c. 14, D.Lgs. 165/2001): in base a quanto contenuto nella stessa dichiarazione, non risultano situazioni attuali o potenziali di conflitto di interesse.</p>'
      . ($dirigente ? '<p' . ($web ? '' : ' class="firma"') . '>Il Dirigente scolastico<br>' . $e($dirigente) . '</p>' : '')
      . '<p class="small"><em>Attestazione generata dai dati comunicati dall\'Istituto alla banca dati PerlaPA (attestazione dell\'insussistenza di conflitti di interesse: sì).</em></p>';
  }

  /**
   * Genera il PDF dell'attestazione (dompdf) nei file privati.
   */
  protected static function pdf(array $r, string $percettore, string $nomeFile): FileInterface {
    $e = fn($s) => Html::escape((string) $s);
    $scuola = \Drupal::config('system.site')->get('name');
    $sedi = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'luogo', 'field_sede_legale' => 1]);
    $sede = $sedi ? reset($sedi) : NULL;
    $indirizzo = '';
    if ($sede && $sede->hasField('field_indirizzo') && !$sede->get('field_indirizzo')->isEmpty()) {
      $a = $sede->get('field_indirizzo')->first();
      $indirizzo = trim($a->address_line1 . ' - ' . $a->postal_code . ' ' . $a->locality . ($a->administrative_area ? ' (' . $a->administrative_area . ')' : ''), ' -');
    }
    $html = '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>Attestazione conflitto di interesse - ' . $e($percettore) . '</title><style>'
      . '@page{margin:2.5cm 2.2cm}body{font-family:"DejaVu Sans",sans-serif;font-size:11pt;line-height:1.5;color:#111}'
      . '.intestazione{text-align:center;border-bottom:1px solid #444;padding-bottom:8px;margin-bottom:28px}.intestazione strong{font-size:13pt}'
      . 'h1{font-size:13pt;text-align:center;margin:24px 0}.centro{text-align:center;margin:18px 0}.firma{margin-top:40px;margin-left:55%;text-align:center}.small{font-size:8.5pt;color:#444;margin-top:40px}'
      . '</style></head><body>'
      . '<div class="intestazione"><strong>' . $e($scuola) . '</strong>' . ($indirizzo ? '<br>' . $e($indirizzo) : '') . '</div>'
      . '<h1>ATTESTAZIONE DI INSUSSISTENZA DI SITUAZIONI<br>DI CONFLITTO DI INTERESSE</h1>'
      . self::testoAttestazione($r, $percettore, FALSE)
      . '</body></html>';

    $opzioni = new Options();
    $opzioni->set('isRemoteEnabled', FALSE);
    $opzioni->set('defaultFont', 'DejaVu Sans');
    $opzioni->set('tempDir', \Drupal::service('file_system')->getTempDirectory());
    $dompdf = new Dompdf($opzioni);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4');
    $dompdf->addInfo('Title', 'Attestazione di insussistenza di situazioni di conflitto di interesse - ' . $percettore);
    $dompdf->addInfo('Author', $scuola);
    $dompdf->render();

    $cartella = 'private://documento/allegati/at/attestazioni/' . ($r['annoConferimento'] ?? date('Y'));
    \Drupal::service('file_system')->prepareDirectory($cartella, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $file = \Drupal::service('file.repository')->writeData($dompdf->output(), $cartella . '/' . $nomeFile, FileExists::Replace);
    $file->setOwnerId(1);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Nome del file dell'attestazione (cambia se cambiano percettore o estremi).
   */
  protected static function nomeFile(array $r, string $percettore): string {
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(\Drupal::service('transliteration')->transliterate($percettore, 'it'))), '-');
    $hash = substr(md5($r['idIncarico'] . '|' . $percettore . '|' . $r['estremiIncarico']), 0, 8);
    return 'attestazione-conflitto-interessi-' . ($r['annoConferimento'] ?? '') . '-' . mb_substr($slug, 0, 60) . '-' . $hash . '.pdf';
  }

  /**
   * Struttura della dirigenza (responsabile dei documenti e firmatario).
   */
  public static function dirigenza(): ?NodeInterface {
    $nodi = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
    $scelta = NULL;
    foreach ($nodi as $nodo) {
      if ($nodo->get('field_tipologia_struttura')->entity?->label() !== 'Dirigenza scolastica' || !$nodo->get('field_struttura_organizzativa')->isEmpty()) {
        continue;
      }
      if (!preg_match('/staff|collaborator/i', $nodo->label())) {
        return $nodo;
      }
      $scelta ??= $nodo;
    }
    return $scelta;
  }

  /**
   * Data dell'API (millisecondi dal 1970, in UTC) come data senza ora.
   */
  protected static function data($ms): ?DrupalDateTime {
    if ($ms === NULL || $ms === '' || !is_numeric($ms)) {
      return NULL;
    }
    $giorno = gmdate('Y-m-d', (int) floor(((float) $ms) / 1000));
    return new DrupalDateTime($giorno . 'T00:00:00', 'UTC');
  }

  /**
   * Nome del percettore: maiuscole iniziali, codice fiscale/P.IVA tolto.
   */
  protected static function nome(string $nome): string {
    $nome = trim(preg_replace('/\s*\(\s*[0-9A-Z]{11,16}\s*\)\s*$/i', '', $nome));
    if ($nome === mb_strtoupper($nome)) {
      $nome = mb_convert_case(mb_strtolower($nome), MB_CASE_TITLE);
      $nome = preg_replace_callback('/\b(A\.?S\.?D\.?|S\.?R\.?L\.?|S\.?P\.?A\.?|C\.?R\.?I\.?A\.?F\.?|Onlus|Aps)\b/iu', fn($m) => mb_strtoupper($m[0]), $nome);
    }
    return $nome;
  }

  /**
   * Ragione dell'incarico senza la tipologia contrattuale iniziale.
   *
   * Spazi e trattini finali tolti; il testo tutto maiuscolo passa in maiuscola
   * di frase, tenendo le sigle note.
   */
  public static function ragione(string $ragione): string {
    $ragione = trim(preg_replace('/\s+/u', ' ', $ragione));
    $testo = preg_replace('/^(Collaborazione|Prestazione Occasionale|Consulenza|Incarico)\s*-\s*/iu', '', $ragione);
    $testo = trim(preg_replace('/[\s\-–]+$/u', '', $testo));
    $testo = preg_replace('/(\S)\(/u', '$1 (', $testo);
    if ($testo === '') {
      return $ragione;
    }
    if (preg_match('/\p{Lu}{3}/u', $testo) && $testo === mb_strtoupper($testo)) {
      $testo = mb_strtoupper(mb_substr($testo, 0, 1)) . mb_strtolower(mb_substr($testo, 1));
      $testo = preg_replace_callback('/\b(rspp|pnrr|ue|ict|ata|dsga|stem|clil|fse|pon|asd)\b/iu', fn($m) => mb_strtoupper($m[0]), $testo);
    }
    return $testo;
  }

  /**
   * Termine di tassonomia per nome (creato se manca).
   */
  protected static function termine(string $vocabolario, string $nome): ?int {
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $termini = $storage->loadByProperties(['vid' => $vocabolario, 'name' => $nome]);
    if ($termini) {
      return (int) reset($termini)->id();
    }
    $termine = $storage->create(['vid' => $vocabolario, 'name' => $nome]);
    $termine->save();
    return (int) $termine->id();
  }

}
