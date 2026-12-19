<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\node\NodeInterface;

/**
 * Lettura prudente di CIG, affidatario e importo dal PDF di una determina negoziale.
 *
 * Riproduce DeterminaExtractor del modulo PASW at_provvedimenti_semestrali (IC Turbigo,
 * novembre 2026), senza le regole scritte per singoli affidatari. Serve all'elenco
 * semestrale dei provvedimenti (D.Lgs. 33/2013, art. 23, c. 1, lett. b): vedi
 * ProvvedimentiSemestrali.
 */
final class DeterminaPdf {

  /**
   * Estrae i dati da un PDF senza modificarlo.
   */
  public static function extract(string $path): array {
    $result = [
      'cig' => NULL,
      'affidatario' => NULL,
      'importo' => NULL,
      'regime_iva' => NULL,
      'stato' => 'incompleto',
    ];

    if (!is_file($path) || !is_readable($path)
      || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
      return $result;
    }

    // Limite di 15 secondi per evitare elaborazioni bloccanti.
    try {
      $ghostscript = (new \Symfony\Component\Process\ExecutableFinder())->find('gs');
      if (!$ghostscript && is_executable('/bin/gs')) {
        $ghostscript = '/bin/gs';
      }
      if (!$ghostscript) {
        return $result;
      }

      $process = new \Symfony\Component\Process\Process([
        $ghostscript,
        '-q',
        '-dNOPAUSE',
        '-dBATCH',
        '-sDEVICE=txtwrite',
        '-sOutputFile=-',
        $path,
      ]);
      $process->setTimeout(15);
      $process->run();

      if (!$process->isSuccessful()) {
        return $result;
      }

      $output = $process->getOutput();

      if ($output === '') {
        return $result;
      }
    }
    catch (\Throwable $e) {
      return $result;
    }

    // IC Turbigo: recupero prudente del CIG dal documento.
    // Accetta soltanto codici esplicitamente preceduti da CIG.
    // In presenza di CIG differenti non sceglie arbitrariamente.
    if (preg_match_all(
      '/\\bCIG\\s*(?:n\\.?\\s*)?[:\\-]?\\s*([A-Z0-9]{10})\\b/ui',
      $output,
      $matches
    )) {
      $codes = array_unique(array_map('strtoupper', $matches[1]));
      if (count($codes) === 1) {
        $result['cig'] = reset($codes);
      }
    }

    $text = $output;
    $full_text = $text;
    $text = preg_replace('/[ \\t]+/u', ' ', $text);

    // Conserva anche l'oggetto, che puo contenere l'importo contrattuale.
    $header = $text;
    if (preg_match('/\\bIL\\s+DIRIGENTE\\s+SCOLASTICO\\b/ui', $header, $m, PREG_OFFSET_CAPTURE)) {
      $header = substr($header, 0, $m[0][1]);
    }

    // Ricerca soltanto importi contrattuali espliciti nell'intestazione.
    if (preg_match_all(
      '/\\bimporto\\s+contrattuale\\s+(?:di\\s+|pari\\s+a\\s+|pari\\s+ad\\s+)?€\\s*([0-9.]+,[0-9]{2})\\s*\\(?IVA\\s+(inclusa|esclusa)\\)?/ui',
      $header,
      $amounts,
      PREG_SET_ORDER
    )) {
      foreach ($amounts as $amount) {
        if ($result['importo'] === NULL || strtolower($amount[2]) === 'inclusa') {
          $result['importo'] = str_replace(',', '.', str_replace('.', '', $amount[1]));
          $result['regime_iva'] = 'IVA ' . strtolower($amount[2]);
        }
      }
    }

    // IC Cermenate: formati alternativi degli importi contrattuali.
    // Considera solo l'importo esplicito nell'oggetto della determina.
    if ($result['importo'] === NULL &&
        preg_match(
          '/\bimporto\s+contrattuale\s+pari\s+a\s*€\s*([0-9][0-9.,]*)(?![0-9.,])\s*["“”\'()]?\s*(?:\(?\s*(IVA\s+(?:inclusa|esclusa|esente|assolta\s+dall[’\x27]editore)|esente\s+IVA))/ui',
          $header,
          $m
        )) {

      $raw = trim($m[1], '.,');

      if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/', $raw)) {
        $value = str_replace(',', '.', str_replace('.', '', $raw));
      }
      elseif (preg_match('/^\d+\.\d{1,2}$/', $raw)) {
        $value = $raw;
      }
      elseif (preg_match('/^\d+,\d{1,2}$/', $raw)) {
        $value = str_replace(',', '.', $raw);
      }
      elseif (preg_match('/^\d+$/', $raw)) {
        $value = $raw;
      }
      else {
        $value = NULL;
      }

      if ($value !== NULL) {
        $result['importo'] = $value;

        $regime = mb_strtolower(trim($m[2]));

        if (strpos($regime, 'assolta') !== FALSE) {
          $result['regime_iva'] = "IVA assolta dall'editore";
        }
        elseif (strpos($regime, 'esente') !== FALSE) {
          $result['regime_iva'] = 'IVA esente';
        }
        elseif (strpos($regime, 'esclusa') !== FALSE) {
          $result['regime_iva'] = 'IVA esclusa';
        }
        elseif (strpos($regime, 'inclusa') !== FALSE) {
          $result['regime_iva'] = 'IVA inclusa';
        }
      }
    }

    // Considera la parte dispositiva, non le soglie normative.
    if (preg_match('/\bD\s*E\s*C\s*I\s*D\s*E\b/ui', $text, $match, PREG_OFFSET_CAPTURE)) {
      $text = substr($text, $match[0][1]);
    }
    elseif (preg_match('/\bDETERMINA\b/ui', $text, $match, PREG_OFFSET_CAPTURE)) {
      $text = substr($text, $match[0][1]);
    }
    else {
      return $result;
    }

    // Identifica un affidatario espresso esplicitamente.
    if (preg_match(
      '/(?:all[’\x27]operatore economico|alla ditta|alla società)\s+(.{3,180}?)\s+(?:CF\s*:|C\.F\.\s*:|P\.I\.\s*:|P\.IVA\s*:|per un importo)/uis',
      $text,
      $matches
    )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $matches[1]));
    }

    // Accetta solo un importo esplicitamente associato all'affidamento.
    if (preg_match(
      '/per\s+un\s+importo(?:\s+complessivo)?(?:\s+delle\s+prestazioni)?\s+pari\s+ad\s*€?\s*([0-9.]+,[0-9]{2})\s*IVA\s+(esclusa|inclusa)/ui',
      $text,
      $matches
    )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $matches[1]));
      $result['regime_iva'] = 'IVA ' . strtolower($matches[2]);
    }

    // Formulazione: "dalla ditta ... servizio ... pari a euro ...".
    // Si analizza esclusivamente la parte dispositiva.
    if ($result['affidatario'] === NULL || $result['importo'] === NULL) {
      if (preg_match(
        '/\bdalla\s+ditta\s+(.{3,180}?)\s+con\s+sede\s+in\s+.{5,180}?\bpari\s+a\s+euro\s+([0-9.]+,[0-9]{2})\s+IVA\s+(esclusa|inclusa)\b/ui',
        $text,
        $matches
      )) {
        $candidate = trim(preg_replace('/\s+/u', ' ', $matches[1]));

        if ($result['affidatario'] === NULL) {
          $result['affidatario'] = $candidate;
        }

        if ($result['importo'] === NULL) {
          $result['importo'] = str_replace(
            ',', '.',
            str_replace('.', '', $matches[2])
          );
          $result['regime_iva'] = 'IVA ' . strtolower($matches[3]);
        }
      }
    }

    // Recupera l'affidatario dall'intestazione solo quando esplicito.
    if ($result['affidatario'] === NULL) {
      if (preg_match(
        '/All[’\\x27]Impresa\\s+individuale\\s+di\\s+(.+?)\\s*[–-]\\s*C\\.F\\./ui',
        $header,
        $m
      )) {
        $result['affidatario'] = 'Impresa individuale di ' . trim($m[1]);
      }
    }

    // IC Cermenate: affidatario esplicito nell'oggetto della determina.
    // Esempio: affidamento diretto a A.S.D. SPORTANDO – progetto yoga.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\baffidamento\s+diretto\s+a(?:lla|ll[’\x27])?\s+(.{3,120}?)\s+[–-]\s+/ui',
          $header,
          $m
        )) {
      $candidate = trim(preg_replace('/\s+/u', ' ', $m[1]));

      if (!preg_match(
        '/(?:MINISTERO|ISTITUTO\s+COMPRENSIVO|Firmato\s+digitalmente)/ui',
        $candidate
      )) {
        $result['affidatario'] = $candidate;
      }
    }

    // Rimuove dettagli anagrafici aggiunti al nome dell'affidatario.
    if ($result['affidatario'] !== NULL) {
      $result['affidatario'] = preg_replace(
        '/\\s*(?:,?\\s+presidente\\s+del\\s+Consiglio|,?\\s+sede\\s+legale|\\s+C\\.?F\\.?\\s*(?:e\\s+P\\.?I\\.?)?\\s*[:])/ui',
        ' | ',
        $result['affidatario'],
        1
      );
      $result['affidatario'] = trim(explode(' | ', $result['affidatario'])[0], " ,;.-");
    }

    // Elimina numeri di pagina isolati che interrompono una frase.
    $text = preg_replace('/\b(all[’\x27]operatore)\s+\d{1,2}\s+(economico)\b/ui', '$1 $2', $text);

    // Formulazioni dei dispositivi: operatore economico o ditta.
    if ($result['affidatario'] === NULL) {
      if (preg_match(
        '/all[’\x27]operatore\s+economico\s+(.{3,160}?),\s*per\s+un\s+importo/ui',
        $text,
        $m
      )) {
        $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
      }
      elseif (preg_match(
        '/\bdalla\s+ditta\s+(.{3,120}?)\s+con\s+sede\s+in\b/ui',
        $text,
        $m
      )) {
        $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
      }
    }

    // Importo complessivo esplicitamente indicato nel dispositivo.
    // Non considera prezzi unitari o singole voci.
    if (preg_match(
      '/\b(?:per\s+complessivi|spesa\s+complessiva)\s*€\s*([0-9.]+,[0-9]{2})\s*,?\s*IVA\s+inclusa/ui',
      $text,
      $m
    )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'IVA inclusa';
    }
    elseif (preg_match(
      '/\b(?:per\s+complessivi|spesa\s+complessiva)\s*€\s*([0-9.]+,[0-9]{2})\s*,?\s*IVA\s+esclusa/ui',
      $text,
      $m
    ) && $result['importo'] === NULL) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'IVA esclusa';
    }

    // Coppia di importi complessivi esplicitamente dichiarati.
    // Preferisce il totale IVA inclusa, senza calcoli o somme.
    if (preg_match(
      '/\b(?:per\s+complessivi|importo\s+complessivo(?:\s+di\s+cui\s+al\s+presente\s+provvedimento)?)[^.;]{0,100}?€\s*[0-9.]+,[0-9]{2}\s*IVA\s+esclusa\s+e\s+(?:di\s+)?(?:pari\s+ad?\s+)?€\s*([0-9.]+,[0-9]{2})\s*IVA\s+inclusa/ui',
      $text,
      $m
    )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'IVA inclusa';
    }

    // Determine MEPA: affidatario nell'articolo 2.
    // Il nome termina prima dell'indirizzo o dei dati fiscali.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\bTrattativa\s+Diretta\s+su\s+MEPA\s+alla\s+ditta\s+(.{3,180}?)\s+(?:[–-]\s*(?:VIA|PIAZZA|C\.F\.)|C\.F\.)/uis',
          $text,
          $m
        )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
    }

    // Determine MEPA: importo massimo complessivo nell'articolo 3.
    // Non utilizzare l'importo pro capite.
    if ($result['importo'] === NULL &&
        preg_match(
          '/\bL[’\x27]importo\s+massimo\s+oggetto\s+della\s+spesa\s+è\s+determinato\s+in\s+euro\s*€\s*([0-9.]+,[0-9]{2})\b/ui',
          $text,
          $m
        )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));

      if (preg_match(
        '/\bregime\s+IVA\s+speciale\s*-\s*art\.\s*74\s*Ter\b/ui',
        $text
      )) {
        $result['regime_iva'] = 'Regime IVA speciale art. 74-ter';
      }
    }

    // Decisioni a contrarre con affidamento diretto effettivo.
    // Esempio: "nei confronti dell'operatore economico Nome Cognome Guida".
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\bnei\s+confronti\s+dell[’\x27]operatore\s+economico\s+(.{3,120}?)\s+Guida\b/uis',
          $text,
          $m
        )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
    }

    // Importo esplicitamente deliberato, non soggetto a IVA.
    if ($result['importo'] === NULL &&
        preg_match(
          '/\bper\s+un\s+totale\s+di\s*€\s*([0-9.]+,[0-9]{2})\s+non\s+soggetto\s+ad\s+Iva\b/ui',
          $text,
          $m
        )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'Non soggetto a IVA';
    }

    // IC Cermenate: importo contrattuale esplicito con IVA esente.
    // Ricerca nell'intestazione, prima delle citazioni normative.
    if ($result['importo'] === NULL &&
        preg_match(
          '/\bimporto\s+contrattuale\s+pari\s+a\s*€\s*([0-9.]+,[0-9]{2})\s*\(?IVA\s+esente\)?/ui',
          $header,
          $m
        )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'IVA esente';
    }

    // IC Cermenate: affidatario individuato espressamente nella motivazione.
    // Non considera riferimenti generici a operatori economici.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\bper\s+l[’\x27]individuazione\s+del(?:la)?\s+(.{3,160}?)\s+per\s+un\s+importo\s+pari\s+a\s*€\s*[0-9.]+,[0-9]{2}\s*\(?IVA\s+esente\)?/uis',
          $full_text,
          $m
        )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
    }

    // IC Cermenate: affidatari da individuazione e affidamento.
    // Richiede un importo esplicitamente associato all'operatore.
    if ($result['affidatario'] === NULL) {
      $supplier_patterns = [
        '/\bper\s+l[’\x27]individuazione\s+dell[’\x27]operatore\s+economico\s+(.{3,130}?)\s+per\s+un\s+importo\s+pari\s+a\s*€/uis',
        '/\ball[’\x27]operatore\s+economico\s+(.{3,130}?)\s+per\s+un\s+importo\s+complessivo\s+delle\s+prestazioni\s+pari\s+ad?\s*€/uis',
      ];

      foreach ($supplier_patterns as $pattern) {
        if (preg_match($pattern, $full_text, $m)) {
          $name = trim(preg_replace('/\s+/u', ' ', $m[1]));

          // Evita nomi attraversati da intestazioni o piè di pagina.
          if (!preg_match(
            '/(?:Firmato\s+digitalmente|MINISTERO\s+DELL|ISTITUTO\s+COMPRENSIVO|Codice\s+dell[’\x27]Amministrazione)/ui',
            $name
          )) {
            $result['affidatario'] = trim($name, " ,;.-");
            break;
          }
        }
      }
    }

    // IC Cermenate: affidatario identificato nel DURC.
    if (preg_match(
      '/\b(?:ACQUISITO|AQUISITO)\s+il\s+DURC\s+dell[’\x27]operatore\s+economico\s+([^\r\n;]{3,120})/ui',
      $full_text,
      $m
    )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
    }

    // IC Cermenate: affidamento diretto all'esperto.
    // Richiede un importo esplicitamente associato all'incarico.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\ball[’\x27]esperto\s+(.{3,120}?),\s*per\s+un\s+importo\s+complessivo\s+delle\s+prestazioni\s+pari\s+ad?\s*€/uis',
          $text,
          $m
        )) {
      $candidate = trim(preg_replace('/\s+/u', ' ', $m[1]));

      if (!preg_match(
        '/(?:Firmato\s+digitalmente|MINISTERO\s+DELL|ISTITUTO\s+COMPRENSIVO|Codice\s+dell[’\x27]Amministrazione)/ui',
        $candidate
      )) {
        $result['affidatario'] = $candidate;
      }
    }

    // IC Cermenate: incarico professionale medico competente.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\bincarico\s+professionale\s+medico\s+competente,\s*al\s+(Dott\.\s+.{3,90}?),\s*per\s+un\s+importo/ui',
          $text,
          $m
        )) {
      $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
    }

    // IC Cermenate: esclude i riferimenti al preventivo dal nome.
    if ($result['affidatario'] !== NULL) {
      $result['affidatario'] = preg_replace(
        '/\s+per\s+aver\s+presentato\s+il\s+preventivo\b.*$/uis',
        '',
        $result['affidatario']
      );
    }

    // IC Cermenate: recupero importi deliberati 2023-2026.
    // Non sovrascrive importi già riconosciuti.
    if ($result['importo'] === NULL) {
      $normalized = preg_replace('/\s+/u', ' ', $text);

      $money = '(?:€\s*\.?\s*|euro\s+)([0-9][0-9.,]*)';
      $patterns = [
        '/\bdi\s+autorizzare\s+la\s+spesa\s+complessiva\s+(?:di\s+)?' . $money . '/ui',
        '/\b(?:impegnare|autorizzare)\s+la\s+spesa\s+complessiva\s+(?:di\s+)?' . $money . '/ui',
        '/\bspesa\s+complessiva\s+per\s+l[’\x27]acquisto.{0,80}?\bammonta\s+a\s*' . $money . '/ui',
        '/\bper\s+una\s+spesa\s+complessiva\s+di\s*' . $money . '/ui',
        '/\bimporto\s+complessivo\s+delle\s+prestazioni\s+pari\s+ad?\s*' . $money . '/ui',
        '/\bper\s+un\s+totale\s+complessivo\s*(?:di\s+)?' . $money . '/ui',
      ];

      foreach ($patterns as $pattern) {
        if (!preg_match($pattern, $normalized, $m, PREG_OFFSET_CAPTURE)) {
          continue;
        }

        $raw = rtrim($m[1][0], '.,');
        $value = NULL;

        if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/', $raw)) {
          $value = str_replace(',', '.', str_replace('.', '', $raw));
        }
        elseif (preg_match('/^\d+\.\d{1,2}$/', $raw)) {
          $value = $raw;
        }
        elseif (preg_match('/^\d+,\d{1,2}$/', $raw)) {
          $value = str_replace(',', '.', $raw);
        }
        elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $raw)) {
          $value = str_replace('.', '', $raw);
        }
        elseif (preg_match('/^\d+$/', $raw)) {
          $value = $raw;
        }

        if ($value === NULL || (float) $value <= 0) {
          continue;
        }

        $context = mb_substr(
          $normalized,
          mb_strlen(substr($normalized, 0, $m[0][1])),
          240
        );

        if (preg_match('/\b(?:opzione\s+di\s+rinnovo|con\s+opzione\s+rinnovo)\b/ui', $context)) {
          continue;
        }

        $result['importo'] = $value;

        if (preg_match('/fuori\s+campo\s+IVA/ui', $context)) {
          $result['regime_iva'] = 'Fuori campo IVA';
        }
        elseif (preg_match('/(?:esente\s+IVA|IVA\s+esente)/ui', $context)) {
          $result['regime_iva'] = 'IVA esente';
        }
        elseif (preg_match('/(?:IVA\s+(?:inclusa|compresa)|(?:compreso|compresa)\s+IVA)/ui', $context)) {
          $result['regime_iva'] = 'IVA inclusa';
        }
        elseif (preg_match('/IVA\s+esclusa/ui', $context)) {
          $result['regime_iva'] = 'IVA esclusa';
        }
        elseif (preg_match('/omnicomprensiv[ao]/ui', $context)) {
          $result['regime_iva'] = 'Omnicomprensivo';
        }

        break;
      }
    }

    // IC Cermenate: importo deliberato lordo Stato.
    // Non viene classificato come IVA inclusa o esente.
    if (preg_match(
      '/\bimporto\s+complessivo\s+delle\s+prestazioni\s+pari\s+ad\s*€\s*([0-9.]+,[0-9]{2})\s*,?\s*lordo\s+stato\b/ui',
      $text,
      $m
    )) {
      $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
      $result['regime_iva'] = 'Lordo Stato';
    }

    // Affidatari professionisti ed enti nella disposizione di affidamento.
    if ($result['affidatario'] === NULL &&
        preg_match(
          '/\b(?:alla|al)\s+((?:Dott\.?\s*ssa|Dott\.?|Ing\.?|Avv\.?|Prof\.?\s*ssa|Prof\.?|Consultorio)\s+.{3,120}?)\s*,\s*per\s+un\s+importo\b/ui',
          $text,
          $m
        )) {
      $candidate = trim(preg_replace('/\s+/u', ' ', $m[1]));

      if (!preg_match(
        '/\b(?:DIRIGENTE\s+SCOLASTICO|RESPONSABILE\s+UNICO|RUP)\b/ui',
        $candidate
      )) {
        $result['affidatario'] = $candidate;
      }
    }

    // Rimuove i dati fiscali eventualmente incorporati nella denominazione.
    // Conserva esclusivamente il nome dell'operatore economico.
    if ($result['affidatario'] !== NULL) {
      $result['affidatario'] = preg_replace(
        '/\s+(?:CF\s*\/\s*P\.?\s*I\.?|C\.?\s*F\.?\s+e\s+P\.?\s*IVA|C\.?\s*F\.?|P\.?\s*IVA|P\.?\s*I\.?)\s*:?\s*(?:[A-Z0-9]*)\s*$/ui',
        '',
        $result['affidatario']
      );

      $result['affidatario'] = trim(
        $result['affidatario'],
        " \t\n\r\0\x0B,;-"
      );
    }

    // Normalizza la spaziatura dopo l'abbreviazione S.
    // Esempio: S.Francesco -> S. Francesco.
    if ($result['affidatario'] !== NULL) {
      $result['affidatario'] = preg_replace(
        '/(?<=\bS\.)(?=[A-ZÀ-Ý][a-zà-ÿ])/u',
        ' ',
        $result['affidatario']
      );
    }


    // IC Turbigo: importi espliciti nelle decisioni a contrarre.
    // Non calcola IVA e non somma importi parziali.
    if ($result['importo'] === NULL) {
      $patterns = [
        ['/\bper\s+un\s+importo\s+netto\s+di\s*€\s*([0-9.]+,[0-9]{2})/ui', 'Netto'],
        ['/\bcosto\s+di\s*€\s*([0-9.]+,[0-9]{2})\s+omnicomprensivo/ui', 'Omnicomprensivo'],
        ['/\bspesa\s+per\s+una\s+somma\s+complessiva\s+di\s*€\s*([0-9.]+,[0-9]{2})/ui', 'Complessivo'],
        ['/\bimpegno\s+di\s+spesa\s+per\s+una\s+somma\s+complessiva\s+di\s*€\s*([0-9.]+,[0-9]{2})/ui', 'Complessivo'],
      ];

      foreach ($patterns as $entry) {
        if (preg_match($entry[0], $full_text, $m)) {
          $result['importo'] = str_replace(',', '.', str_replace('.', '', $m[1]));
          $result['regime_iva'] = $entry[1];
          break;
        }
      }
    }

    // Fornitore esplicitamente identificato nella motivazione.
    if ($result['affidatario'] === NULL &&
        preg_match('/\bla\s+ditta\s+scelta\s+è\s+([^\r\n;]{3,120})/ui', $full_text, $m)) {
      $result['affidatario'] = trim($m[1]);
    }


    // IC Turbigo: affidatari di associazioni, esperti e studi.
    if ($result['affidatario'] === NULL) {
      $supplier_patterns = [
        '/\ball[’\x27]associazione\s+([^\r\n;]{3,100}?)\s+al\s+costo\s+di\b/ui',
        '/\ball[’\x27]esperta\s+([^\r\n;]{3,100}?)\s+al\s+costo\s+di\b/ui',
      ];

      foreach ($supplier_patterns as $pattern) {
        if (preg_match($pattern, $full_text, $m)) {
          $result['affidatario'] = trim(preg_replace('/\s+/u', ' ', $m[1]));
          break;
        }
      }
    }

    // IC Turbigo: priorita dispositivo v2.
    // Il dispositivo prevale su impegni, finanziamenti e premesse.
    $dispositivo = preg_replace('/\s+/u', ' ', $text);


    // Importo dell'affidamento espresso nel dispositivo.
    if (preg_match(
      '/\bal\s+costo\s+di\s+euro\s+([0-9.]+,[0-9]{2})\s+lordi?\b/ui',
      $dispositivo, $m
    )) {
      $result['importo'] = str_replace(",", ".", str_replace(".", "", $m[1]));
      $result['regime_iva'] = 'Lordo omnicomprensivo';
    }

    // MEPA: totale lordo massimo, non finanziamento del progetto.
    if (preg_match(
      '/\bL[’\x27]importo\s+massimo\s+oggetto\s+della\s+spesa\b.{0,500}?\bImporto\s+lordo\s+totale:\s*€\s*([0-9.]+,[0-9]{2})/ui',
      $dispositivo, $m
    )) {
      $result['importo'] = str_replace(",", ".", str_replace(".", "", $m[1]));
      $result['regime_iva'] = 'Massimo lordo previsto';
    }

    // Assicurazioni: non confondere premio pro capite e totale presunto.
    if (preg_match(
      '/\bpremio\s+pro[\s-]*capite\s*€\s*[0-9.]+,[0-9]{2}/ui',
      $dispositivo
    ) && preg_match(
      '/\bassicurazion/ui',
      $dispositivo
    )) {
      $result['importo'] = NULL;
      $result['regime_iva'] = 'Premio unitario; totale non definitivo';
    }


    if ($result['affidatario'] !== NULL && $result['importo'] !== NULL) {
      $result['stato'] = 'ok';
    }

    return $result;
  }


  /**
   * Tipologia dei documenti letti (keryx: "Determine negoziali").
   */
  const TIPOLOGIA = 'Determine negoziali';

  /**
   * Campi del Documento compilati dalla lettura (update 10036; field_importo è di keryx).
   */
  const CAMPO_AFFIDATARIO = 'field_affidatario';
  const CAMPO_IMPORTO = 'field_importo';
  const CAMPO_REGIME = 'field_regime_importo';

  /**
   * Il documento è una determina negoziale?
   */
  public static function isDetermina(NodeInterface $node): bool {
    if ($node->bundle() !== 'documento' || !$node->hasField('field_tipologia_documento') || !$node->hasField(self::CAMPO_AFFIDATARIO)) {
      return FALSE;
    }
    $tipologia = $node->get('field_tipologia_documento')->entity;
    return $tipologia && $tipologia->label() === self::TIPOLOGIA;
  }

  /**
   * Primo PDF tra gli allegati.
   */
  public static function pdf(NodeInterface $node): ?string {
    foreach ($node->get('field_allegati')->referencedEntities() as $file) {
      if (strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION)) === 'pdf') {
        $path = \Drupal::service('file_system')->realpath($file->getFileUri());
        if ($path && is_file($path)) {
          return $path;
        }
      }
    }
    return NULL;
  }

  /**
   * Compila i campi vuoti di un documento con i dati letti dal PDF.
   *
   * Non sovrascrive mai un valore già presente (inserito a mano o letto prima).
   *
   * @return array
   *   Nomi dei campi compilati.
   */
  public static function compila(NodeInterface $node, array $dati): array {
    $fatti = [];
    if ($dati['affidatario'] !== NULL && $node->get(self::CAMPO_AFFIDATARIO)->isEmpty()) {
      $node->set(self::CAMPO_AFFIDATARIO, mb_substr($dati['affidatario'], 0, 255));
      $fatti[] = 'affidatario';
    }
    if ($dati['importo'] !== NULL && $node->get(self::CAMPO_IMPORTO)->isEmpty()) {
      $node->set(self::CAMPO_IMPORTO, $dati['importo']);
      $fatti[] = 'importo';
      if ($node->hasField(self::CAMPO_REGIME) && $node->get(self::CAMPO_REGIME)->isEmpty() && $dati['regime_iva']) {
        $node->set(self::CAMPO_REGIME, $dati['regime_iva']);
      }
    }
    if ($dati['cig'] !== NULL && $node->hasField('field_cig') && trim((string) $node->get('field_cig')->value) === '') {
      $node->set('field_cig', $dati['cig']);
      $fatti[] = 'CIG';
    }
    return $fatti;
  }

  /**
   * hook_node_presave(): legge il PDF di una determina negoziale pubblicata.
   *
   * Solo se manca l'affidatario o l'importo, e su un aggiornamento solo se sono
   * cambiati gli allegati o il documento era non pubblicato.
   */
  public static function alSalvataggio(NodeInterface $node): void {
    if (!self::isDetermina($node) || !$node->isPublished() || $node->get('field_allegati')->isEmpty()) {
      return;
    }
    if (!$node->get(self::CAMPO_AFFIDATARIO)->isEmpty() && !$node->get(self::CAMPO_IMPORTO)->isEmpty()) {
      return;
    }
    $originale = $node->original ?? NULL;
    if ($originale instanceof NodeInterface && $originale->isPublished()
      && $originale->get('field_allegati')->getValue() === $node->get('field_allegati')->getValue()) {
      return;
    }
    $path = self::pdf($node);
    if (!$path) {
      return;
    }
    $dati = self::extract($path);
    $fatti = self::compila($node, $dati);
    $mancanti = [];
    foreach ([self::CAMPO_AFFIDATARIO => 'affidatario', self::CAMPO_IMPORTO => 'importo'] as $campo => $nome) {
      if ($node->get($campo)->isEmpty()) {
        $mancanti[] = $nome;
      }
    }
    $messenger = \Drupal::messenger();
    if ($fatti) {
      $messenger->addStatus(t('Provvedimenti semestrali (art. 23): letti dal PDF @campi.', ['@campi' => implode(', ', $fatti)]));
    }
    if ($mancanti) {
      $messenger->addWarning(t('Provvedimenti semestrali (art. 23): lettura automatica del PDF non riuscita per @campi. Inserirli nel riquadro "Amministrazione trasparente" del documento.', ['@campi' => implode(', ', $mancanti)]));
    }
    \Drupal::logger('custom_config_keryx')->info('Determina @t: letti @f; mancano @m.', ['@t' => $node->label(), '@f' => implode(', ', $fatti) ?: '-', '@m' => implode(', ', $mancanti) ?: '-']);
  }

}
