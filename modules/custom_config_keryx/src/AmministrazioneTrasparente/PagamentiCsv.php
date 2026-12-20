<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;

/**
 * Dati sui pagamenti (obbligo 9537; D.Lgs. 33/2013, art. 4-bis, c. 2): CSV dal PDF.
 *
 * Riproduce il modulo at_pagamenti_csv di PASW. Lo schema ANAC dell'art. 4-bis
 * (delibera 495/2024, all. 1, mod. 481/2025) chiede per ogni pagamento anno,
 * trimestre, categoria di spesa, tipologia di spesa, importo e beneficiario
 * (persona fisica, altro soggetto pubblico e privato, soggetto estero), in
 * formato tabellare. La segreteria carica il prospetto trimestrale in PDF
 * prodotto dal gestionale; quando si salva un documento pubblicato con
 * l'obbligo 9537 (nuovo, appena pubblicato o con allegati cambiati) il sito
 * legge il PDF con Ghostscript e, se il prospetto ha le sei colonne dello
 * schema, allega al documento lo stesso elenco in CSV, nella stessa revisione.
 *
 * Controlli, come PASW: intestazione "Anno … - … Trimestre" e intestazione
 * delle colonne su ogni pagina; ogni riga con sei colonne, anno e trimestre
 * uguali all'intestazione, importo numerico, nessuna cella vuota; tutte le
 * righe di pagamento convertite. Se il titolo del documento indica anno e
 * trimestre devono corrispondere. Se un controllo non torna non si allega
 * nulla e chi salva vede un avviso. Un CSV con lo stesso nome già allegato
 * (anche caricato a mano) non viene mai sostituito.
 */
class PagamentiCsv {

  /**
   * Obbligo keryx "Dati sui pagamenti".
   */
  const OBBLIGO = 9537;

  /**
   * Cartella dei CSV, come i PDF dei prospetti migrati.
   */
  const CARTELLA = 'private://documento/allegati/public/trasparenza/dati_sui_pagamenti';

  /**
   * Trimestri dell'intestazione.
   */
  const TRIMESTRI = ['primo' => 1, 'secondo' => 2, 'terzo' => 3, 'quarto' => 4];

  /**
   * Intestazione delle colonne del CSV (schema ANAC art. 4-bis).
   */
  const COLONNE = ['Anno', 'Trimestre', 'Categoria di spesa', 'Tipologia di spesa', 'Importo', 'Beneficiario'];

  /**
   * Chiamata da hook_node_presave(): allega il CSV nella revisione che si salva.
   */
  public static function alSalvataggio(NodeInterface $node): void {
    if ($node->bundle() !== 'documento' || !$node->isPublished()
      || !$node->hasField('field_obbligo_di_pubblicazione') || !$node->hasField('field_allegati')
      || $node->get('field_allegati')->isEmpty()) {
      return;
    }
    $obblighi = array_map('intval', array_column($node->get('field_obbligo_di_pubblicazione')->getValue(), 'target_id'));
    if (!in_array(self::OBBLIGO, $obblighi, TRUE)) {
      return;
    }
    $originale = $node->original ?? NULL;
    $precedenti = [];
    if ($originale instanceof NodeInterface && $originale->isPublished()) {
      if ($originale->get('field_allegati')->getValue() === $node->get('field_allegati')->getValue()) {
        return;
      }
      foreach ($originale->get('field_allegati')->getValue() as $item) {
        $precedenti[(int) $item['target_id']] = TRUE;
      }
    }
    $nomi = [];
    $pdf = [];
    foreach ($node->get('field_allegati')->referencedEntities() as $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      $nomi[mb_strtolower($file->getFilename())] = TRUE;
      if (strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION)) === 'pdf' && !isset($precedenti[(int) $file->id()])) {
        $pdf[] = $file;
      }
    }
    $messenger = \Drupal::messenger();
    $logger = \Drupal::logger('custom_config_keryx');
    foreach ($pdf as $file) {
      $nomeCsv = preg_replace('/\.pdf$/i', '.csv', $file->getFilename());
      if (isset($nomi[mb_strtolower($nomeCsv)])) {
        continue;
      }
      try {
        [$anno, $trimestre, $righe] = self::leggi(PremiPdf::testo($file));
        if (preg_match('/\b(20\d{2})\b.*\b(primo|secondo|terzo|quarto)\s+trimestre/iu', $node->getTitle(), $m)
          && ((int) $m[1] !== $anno || self::TRIMESTRI[mb_strtolower($m[2])] !== $trimestre)) {
          throw new \RuntimeException('anno o trimestre del PDF diversi da quelli del titolo');
        }
        $csv = self::scriviFile($nomeCsv, self::csv($righe));
      }
      catch (\Throwable $e) {
        $messenger->addWarning(t('Dati sui pagamenti: dal PDF «@file» non è stato possibile ricavare il CSV (@motivo). Il prospetto deve avere le sei colonne dello schema ANAC (anno, trimestre, categoria di spesa, tipologia di spesa, importo, beneficiario); in alternativa allegare a mano il CSV.', ['@file' => $file->getFilename(), '@motivo' => $e->getMessage()]));
        $logger->warning('Dati sui pagamenti, CSV non generato dal file @fid del nodo @nid: @motivo', ['@fid' => $file->id(), '@nid' => $node->id() ?? 'nuovo', '@motivo' => $e->getMessage()]);
        continue;
      }
      $node->get('field_allegati')->appendItem([
        'target_id' => $csv->id(),
        'display' => 1,
        'description' => "Dati sui pagamenti $anno-T$trimestre in formato aperto (CSV)",
      ]);
      $nomi[mb_strtolower($nomeCsv)] = TRUE;
      $messenger->addStatus(t('Dati sui pagamenti: allegato il CSV «@file» (@n pagamenti, @anno, trimestre @t).', ['@file' => $nomeCsv, '@n' => count($righe), '@anno' => $anno, '@t' => $trimestre]));
      $logger->notice('Dati sui pagamenti: CSV @file (@n righe, @anno-T@t) allegato al nodo @nid.', ['@file' => $nomeCsv, '@n' => count($righe), '@anno' => $anno, '@t' => $trimestre, '@nid' => $node->id() ?? 'nuovo']);
    }
  }

  /**
   * Legge il prospetto a sei colonne: [anno, trimestre, righe].
   *
   * @throws \RuntimeException
   *   Se il testo non ha la struttura dello schema.
   */
  public static function leggi(string $testo): array {
    if (!preg_match('/Anno\s+(20\d{2})\s*[-–]\s*(Primo|Secondo|Terzo|Quarto)\s+Trimestre/iu', $testo, $m)) {
      throw new \RuntimeException('intestazione anno e trimestre non trovata');
    }
    $anno = (int) $m[1];
    $trimestre = self::TRIMESTRI[mb_strtolower($m[2])];
    $intestazione = '/Categoria di spesa\s+Tipologia\s+(?:di\s*)?spesa\s+Importo\s+Beneficiario/iu';
    if (!preg_match($intestazione, $testo)) {
      throw new \RuntimeException('colonne dello schema ANAC non trovate');
    }
    $righe = [];
    $candidate = 0;
    foreach (preg_split('/\R/u', $testo) as $riga) {
      if (!preg_match('/^\s*20\d{2}\s+[1-4]\s{2,}\S/u', $riga)) {
        continue;
      }
      $candidate++;
      $colonne = preg_split('/\s{2,}/u', trim($riga));
      if (count($colonne) !== 6) {
        throw new \RuntimeException('riga con ' . count($colonne) . ' colonne invece di 6');
      }
      if ((int) $colonne[0] !== $anno || (int) $colonne[1] !== $trimestre) {
        throw new \RuntimeException('anno o trimestre di una riga diversi dall\'intestazione');
      }
      if (!preg_match('/^\d+(?:[.,]\d{1,2})?$/', $colonne[4])) {
        throw new \RuntimeException('importo non valido: ' . $colonne[4]);
      }
      $colonne[4] = str_replace(',', '.', $colonne[4]);
      foreach ($colonne as $valore) {
        if ($valore === '') {
          throw new \RuntimeException('cella vuota');
        }
      }
      $righe[] = $colonne;
    }
    if (!$righe) {
      throw new \RuntimeException('nessuna riga di pagamento');
    }
    if ($candidate !== count($righe)) {
      throw new \RuntimeException("righe trovate $candidate, convertite " . count($righe));
    }
    $pagine = preg_match_all('/\bPag\.\s*\d+\b/u', $testo);
    $intestazioni = preg_match_all($intestazione, $testo);
    if ($pagine < 1 || $pagine !== $intestazioni) {
      throw new \RuntimeException("pagine $pagine, intestazioni delle colonne $intestazioni");
    }
    return [$anno, $trimestre, $righe];
  }

  /**
   * Testo del CSV (UTF-8 con BOM, a capo CRLF, separatore ";", virgolette solo se servono: come PASW).
   */
  public static function csv(array $righe): string {
    $campo = fn(string $v) => preg_match('/[;"\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
    $testo = "\xEF\xBB\xBF";
    foreach (array_merge([self::COLONNE], $righe) as $riga) {
      $testo .= implode(';', array_map($campo, $riga)) . "\r\n";
    }
    return $testo;
  }

  /**
   * Salva il CSV come file permanente, senza sovrascrivere file esistenti.
   */
  protected static function scriviFile(string $nome, string $dati): FileInterface {
    $fs = \Drupal::service('file_system');
    $cartella = self::CARTELLA;
    if (!$fs->prepareDirectory($cartella, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new \RuntimeException('cartella dei CSV non scrivibile');
    }
    $uri = $fs->saveData($dati, $cartella . '/' . $nome, FileExists::Rename);
    $file = File::create(['uri' => $uri, 'filename' => $nome, 'status' => 1, 'uid' => \Drupal::currentUser()->id()]);
    $file->save();
    return $file;
  }

}
