<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

/**
 * Bilanci: dati in forma sintetica e in formato tabellare aperto (D.Lgs. 33/2013, art. 29).
 *
 * Art. 29, c. 1: documenti e allegati del bilancio preventivo e consuntivo, e dati in
 * forma sintetica, aggregata e semplificata, anche con rappresentazioni grafiche; dati
 * delle entrate e delle spese in formato tabellare aperto, che ne consenta
 * l'esportazione, il trattamento e il riutilizzo.
 *
 * Nella scuola il bilancio preventivo è il programma annuale (Modello A) e il consuntivo
 * il conto finanziario (Modello H) del D.I. 129/2018 (artt. 5, 22 e 23). I documenti PDF
 * sono documenti con obbligo 9522 e 9524; i dati di questa classe sono nelle impostazioni
 * di keryx (chiave bilanci_dati), per esercizio: aggregati (livello 1) e, se caricati dal
 * kit di migrazione leggendo i modelli, le voci (livello 2).
 *
 * Esercizi pubblicati (art. 8, c. 3: cinque anni dal 1° gennaio dell'anno successivo a
 * quello della pubblicazione): il programma annuale è approvato entro l'anno precedente
 * all'esercizio o all'inizio dell'esercizio, il conto consuntivo nell'anno successivo.
 */
class Bilanci {

  /**
   * Obblighi keryx.
   */
  const PREVENTIVO = 9522;
  const CONSUNTIVO = 9524;

  /**
   * Tipi di bilancio: obbligo, modello, nome.
   */
  const TIPI = [
    'preventivo' => [self::PREVENTIVO, 'A', 'Programma annuale'],
    'consuntivo' => [self::CONSUNTIVO, 'H', 'Conto consuntivo'],
  ];

  /**
   * Aggregati (livello 1) del piano dei conti delle istituzioni scolastiche.
   */
  const AGGREGATI = [
    'entrate' => [
      '01' => 'Avanzo di amministrazione presunto',
      '02' => 'Finanziamenti dall\'Unione europea',
      '03' => 'Finanziamenti dello Stato',
      '04' => 'Finanziamenti dalla Regione',
      '05' => 'Finanziamenti da enti locali o da altre istituzioni',
      '06' => 'Contributi da privati',
      '07' => 'Proventi da gestione economica',
      '08' => 'Rimborsi e restituzione di somme',
      '09' => 'Alienazione di beni materiali',
      '10' => 'Alienazione di beni immateriali',
      '11' => 'Sponsor e utilizzo locali',
      '12' => 'Altre entrate',
      '13' => 'Mutui',
    ],
    'spese' => [
      'A' => 'Attività',
      'P' => 'Progetti',
      'G' => 'Gestioni economiche',
      'R' => 'Fondo di riserva',
      'D' => 'Disavanzo di amministrazione',
      'Z' => 'Disponibilità finanziaria da programmare',
    ],
  ];

  /**
   * Colonne degli importi: chiave => [entrate, spese] per il consuntivo.
   */
  const COLONNE = [
    'programmato' => ['Programmazione definitiva', 'Programmazione definitiva'],
    'accertato' => ['Somme accertate', 'Somme impegnate'],
    'riscosso' => ['Somme riscosse', 'Somme pagate'],
    'residuo' => ['Rimaste da riscuotere', 'Rimaste da pagare'],
  ];

  /**
   * Tutti i dati caricati, dal più recente.
   *
   * @return array
   *   Ogni elemento: esercizio, tipo, modello, voci.
   */
  public static function dati(): array {
    $dati = \Drupal::config('custom_config_keryx.settings')->get('bilanci_dati') ?? [];
    usort($dati, fn($a, $b) => [$b['esercizio'], $a['tipo']] <=> [$a['esercizio'], $b['tipo']]);
    return $dati;
  }

  /**
   * Primo esercizio ancora pubblicato per un tipo (art. 8, c. 3).
   *
   * Preventivo: approvato al più presto alla fine dell'anno precedente (anno di
   * pubblicazione esercizio - 1). Consuntivo: approvato l'anno successivo (esercizio + 1).
   * Pubblicato fino al 31/12 dell'anno di pubblicazione + 5.
   */
  public static function primoEsercizio(string $tipo): int {
    $anno = (int) date('Y');
    return $tipo === 'preventivo' ? $anno - 4 : $anno - 6;
  }

  /**
   * Esercizi pubblicati di un tipo, dal più recente.
   */
  public static function pubblicati(string $tipo): array {
    return array_values(array_filter(self::dati(), fn($d) => $d['tipo'] === $tipo && (int) $d['esercizio'] >= self::primoEsercizio($tipo)));
  }

  /**
   * Descrizione di una voce: quella standard per gli aggregati.
   */
  public static function descrizione(array $v): string {
    return (int) $v['livello'] === 1 ? (self::AGGREGATI[$v['sezione']][$v['codice']] ?? $v['descrizione']) : $v['descrizione'];
  }

  /**
   * Importo in euro, formato italiano.
   */
  public static function euro(?float $v): string {
    return $v === NULL ? '' : '€ ' . number_format($v, 2, ',', '.');
  }

  /**
   * Percentuale con due decimali.
   */
  protected static function percentuale(?float $parte, ?float $totale): ?float {
    return ($parte === NULL || !$totale) ? NULL : round($parte / $totale * 100, 2);
  }

  /**
   * Barra orizzontale (rappresentazione grafica; il dato resta nel testo della cella).
   */
  protected static function barra(?float $percentuale): string {
    if ($percentuale === NULL) {
      return '';
    }
    $larghezza = max(0, min(100, $percentuale));
    return '<div class="progress mt-1" style="height:.4rem" aria-hidden="true"><div class="progress-bar" role="presentation" style="width:' . number_format($larghezza, 2, '.', '') . '%"></div></div>';
  }

  /**
   * Pagina 9522 o 9524: un riquadro per esercizio, il più recente aperto.
   */
  public static function build(string $tipo): array {
    $e = fn($s) => Html::escape((string) $s);
    [, $modello, $nome] = self::TIPI[$tipo];
    $esercizi = self::pubblicati($tipo);
    $build = [];
    if ($esercizi) {
      $html = '<h2 class="h4">Dati in forma sintetica e in formato aperto</h2>'
        . '<p>' . ($tipo === 'preventivo'
          ? 'Entrate e spese previste dal programma annuale di ciascun esercizio finanziario (Modello A), per aggregato e per voce'
          : 'Entrate e spese del conto finanziario di ciascun esercizio (Modello H): programmazione definitiva, somme accertate e riscosse, impegnate e pagate, per aggregato e per voce')
        . ' (D.Lgs. 33/2013, art. 29, c. 1; D.I. 129/2018). Le barre mostrano ' . ($tipo === 'preventivo' ? 'la quota sul totale' : 'la percentuale accertata o impegnata sulla programmazione definitiva')
        . '. I documenti ufficiali sono elencati sotto; i dati si possono scaricare in CSV e JSON.</p>'
        . '<p>' . self::scarica($tipo, 'tutti', 'Tutti gli esercizi') . '</p>';
      foreach ($esercizi as $i => $d) {
        $html .= '<details class="mb-3 border rounded p-3"' . ($i === 0 ? ' open' : '') . '><summary class="h5 mb-0">' . $e($nome . ' ' . $d['esercizio']) . '</summary><div class="mt-3">'
          . self::tabelle($d) . '<p class="mb-0">' . self::scarica($tipo, (string) $d['esercizio'], 'Esercizio ' . $d['esercizio']) . '</p></div></details>';
      }
      $build = [
        '#markup' => Markup::create('<section class="section pt-5 pb-0 full-width custom-config-keryx-bilanci"><div class="container"><div class="row variable-gutters"><div class="col-12">' . $html . '</div></div></div></section>'),
        '#weight' => 100,
      ];
    }
    (new CacheableMetadata())
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->setCacheMaxAge(86400)
      ->applyTo($build);
    return $build;
  }

  /**
   * Pulsanti CSV e JSON.
   */
  protected static function scarica(string $tipo, string $esercizio, string $etichetta): string {
    $out = '';
    foreach (['csv' => 'CSV', 'json' => 'JSON'] as $formato => $nome) {
      $url = Url::fromRoute('custom_config_keryx.dati_bilanci', ['tipo' => $tipo, 'formato' => $formato, 'esercizio' => $esercizio])->toString();
      $out .= '<a class="btn btn-outline-primary btn-sm me-2 mb-1" href="' . Html::escape($url) . '">↓ ' . $nome . '<span class="visually-hidden"> – ' . Html::escape($etichetta) . '</span></a>';
    }
    return $out;
  }

  /**
   * Tabelle delle entrate e delle spese di un esercizio.
   */
  protected static function tabelle(array $d): string {
    $e = fn($s) => Html::escape((string) $s);
    $consuntivo = $d['tipo'] === 'consuntivo';
    $out = '';
    foreach (['entrate' => 'Entrate', 'spese' => 'Spese'] as $sezione => $titolo) {
      $voci = array_values(array_filter($d['voci'], fn($v) => $v['sezione'] === $sezione));
      $aggregati = array_filter($voci, fn($v) => (int) $v['livello'] === 1);
      $totale = [];
      foreach (array_keys(self::COLONNE) as $k) {
        $totale[$k] = round(array_sum(array_map(fn($v) => (float) ($v[$k] ?? 0), $aggregati)), 2);
      }
      $colonne = $consuntivo ? array_keys(self::COLONNE) : ['programmato'];
      $intestazione = '<th scope="col">Aggregato e voce</th>';
      foreach ($colonne as $k) {
        $intestazione .= '<th scope="col" class="text-end">' . ($consuntivo ? $e(self::COLONNE[$k][$sezione === 'entrate' ? 0 : 1]) : 'Importo previsto') . '</th>';
      }
      $intestazione .= '<th scope="col" class="text-end">' . ($consuntivo ? ($sezione === 'entrate' ? '% accertato' : '% impegnato') : '% sul totale') . '</th>';
      $corpo = '';
      foreach ($voci as $v) {
        $valori = array_map(fn($k) => isset($v[$k]) && $v[$k] !== NULL ? (float) $v[$k] : NULL, array_combine($colonne, $colonne));
        if (count(array_filter($valori, fn($x) => $x !== NULL && $x != 0)) === 0) {
          continue;
        }
        $perc = $consuntivo ? self::percentuale($valori['accertato'], $valori['programmato']) : self::percentuale($valori['programmato'], $totale['programmato']);
        $aggregato = (int) $v['livello'] === 1;
        $corpo .= '<tr' . ($aggregato ? ' class="fw-semibold"' : ' class="small"') . '>'
          . '<th scope="row"' . ($aggregato ? '' : ' class="fw-normal ps-4"') . '>' . $e($v['codice'] . ' – ' . self::descrizione($v)) . '</th>';
        foreach ($colonne as $k) {
          $corpo .= '<td class="text-end text-nowrap">' . self::euro($valori[$k]) . '</td>';
        }
        $corpo .= '<td class="text-end text-nowrap" style="min-width:7rem">' . ($perc === NULL ? '' : number_format($perc, 2, ',', '.') . '%') . ($aggregato ? self::barra($perc) : '') . '</td></tr>';
      }
      $piede = '<tr><th scope="row">Totale</th>';
      foreach ($colonne as $k) {
        $piede .= '<td class="text-end text-nowrap">' . self::euro($totale[$k]) . '</td>';
      }
      $piede .= '<td class="text-end text-nowrap">' . ($consuntivo && ($p = self::percentuale($totale['accertato'], $totale['programmato'])) !== NULL ? number_format($p, 2, ',', '.') . '%' : '') . '</td></tr>';
      $out .= '<div class="table-responsive"><table class="table table-sm"><caption>' . $e($titolo . ' – esercizio ' . $d['esercizio']) . '</caption><thead><tr>' . $intestazione . '</tr></thead><tbody>' . $corpo . '</tbody><tfoot>' . $piede . '</tfoot></table></div>';
    }
    if ($consuntivo) {
      $somma = fn($sezione, $k) => array_sum(array_map(fn($v) => (float) ($v[$k] ?? 0), array_filter($d['voci'], fn($v) => $v['sezione'] === $sezione && (int) $v['livello'] === 1)));
      $competenza = round($somma('entrate', 'accertato') - $somma('spese', 'accertato'), 2);
      $out .= '<p>' . ($competenza >= 0 ? 'Avanzo' : 'Disavanzo') . ' di competenza (somme accertate meno somme impegnate): <strong>' . self::euro(abs($competenza)) . '</strong>.</p>';
    }
    return $out;
  }

  /**
   * Righe per l'esportazione (solo esercizi pubblicati).
   *
   * @param string $tipo
   *   preventivo o consuntivo.
   * @param string $esercizio
   *   Anno o "tutti".
   *
   * @return array|null
   *   NULL se l'esercizio non è pubblicato.
   */
  public static function esporta(string $tipo, string $esercizio): ?array {
    $esercizi = self::pubblicati($tipo);
    if ($esercizio !== 'tutti') {
      $esercizi = array_values(array_filter($esercizi, fn($d) => (string) $d['esercizio'] === $esercizio));
      if (!$esercizi) {
        return NULL;
      }
    }
    $n = fn($x) => $x === NULL || $x === '' ? NULL : (float) $x;
    $righe = [];
    foreach ($esercizi as $d) {
      foreach ($d['voci'] as $v) {
        $riga = [
          'esercizio' => (int) $d['esercizio'],
          'tipo_bilancio' => $tipo,
          'modello' => $d['modello'] ?? self::TIPI[$tipo][1],
          'sezione' => $v['sezione'],
          'livello' => (int) $v['livello'],
          'codice' => $v['codice'],
          'descrizione' => self::descrizione($v),
        ];
        if ($tipo === 'preventivo') {
          $riga['importo_previsto'] = $n($v['programmato'] ?? NULL);
        }
        else {
          $riga['programmazione_definitiva'] = $n($v['programmato'] ?? NULL);
          $riga['accertato_impegnato'] = $n($v['accertato'] ?? NULL);
          $riga['riscosso_pagato'] = $n($v['riscosso'] ?? NULL);
          $riga['rimasto_da_riscuotere_pagare'] = $n($v['residuo'] ?? NULL);
        }
        $righe[] = $riga;
      }
    }
    return $righe;
  }

  /**
   * CSV (separatore punto e virgola, UTF-8 con BOM, decimali con la virgola).
   */
  public static function csv(array $righe): string {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    if ($righe) {
      fputcsv($out, array_keys($righe[0]), ';');
      foreach ($righe as $r) {
        fputcsv($out, array_map(fn($x) => is_float($x) ? number_format($x, 2, ',', '') : $x, $r), ';');
      }
    }
    rewind($out);
    return stream_get_contents($out);
  }

}
