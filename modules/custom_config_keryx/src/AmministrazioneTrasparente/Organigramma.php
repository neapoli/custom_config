<?php

namespace Drupal\custom_config_keryx\AmministrazioneTrasparente;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\node\NodeInterface;

/**
 * Organigramma (art. 13, c. 1, lett. c, D.Lgs. 33/2013).
 *
 * ANAC (delibera 495/2024, allegato 2 - schema art. 13): "illustrazione in forma
 * semplificata, ai fini della piena accessibilità e comprensibilità dei dati,
 * dell'organizzazione dell'amministrazione"; dall'organigramma si recuperano le
 * informazioni di ciascun ufficio (titolare, competenze, riferimenti e contatti).
 *
 * Il grafico si ricava dalle strutture organizzative scelte nelle impostazioni
 * di keryx (se nessuna: tutte quelle pubblicate), collegate dal campo "Dipende
 * da"; ogni riquadro porta alla pagina della struttura. Disposizione:
 * - riga in alto: la dirigenza al centro, ai lati gli organi collegiali che non
 *   dipendono da altre strutture (es. Consiglio di istituto, con la Giunta sotto);
 * - sotto la dirigenza: le altre strutture, secondo "Dipende da"; i figli che non
 *   hanno a loro volta figli sono in colonna (es. gli uffici sotto la DSGA).
 * Sotto il grafico, la versione testuale accessibile con gli stessi collegamenti
 * (WCAG 2.1, criterio 1.1.1; Linee guida AgID sull'accessibilità).
 */
class Organigramma {

  /**
   * Obbligo keryx "Organigramma - Illustrazione in forma semplificata".
   */
  const OBBLIGO = 9445;

  /**
   * Organi e uffici previsti dalla norma, cercati per titolo nelle strutture.
   *
   * Servono solo per l'avviso nelle impostazioni: titolo => [espressione, norma].
   */
  const PREVISTI = [
    'Consiglio di istituto' => ['/consiglio\s+d.?\s*istituto|consiglio\s+di\s+circolo/i', 'D.Lgs. 297/1994, art. 8'],
    'Giunta esecutiva' => ['/giunta/i', 'D.Lgs. 297/1994, art. 8'],
    'Collegio dei docenti' => ['/collegio\s+(dei\s+)?docenti/i', 'D.Lgs. 297/1994, art. 7'],
    'Comitato per la valutazione dei docenti' => ['/comitato.*valutazione/i', 'D.Lgs. 297/1994, art. 11, come modificato dalla L. 107/2015'],
    'Dirigenza scolastica' => ['/dirigen/i', 'D.Lgs. 165/2001, art. 25'],
    'Direttore dei servizi generali e amministrativi' => ['/servizi\s+generali\s+e\s+amministrativi|dsga/i', 'CCNL Istruzione e ricerca'],
  ];

  /**
   * Dimensioni del grafico (unità del viewBox).
   */
  const L = 190;
  const A = 58;
  const SPAZIO_X = 24;
  const SPAZIO_Y = 46;
  const RIENTRO = 26;
  const MARGINE = 12;

  /**
   * Colori dei riquadri per tipologia (bordo); testo sempre scuro su bianco.
   */
  const COLORI = [
    'Dirigenza scolastica' => '#0066cc',
    'Organo collegiale' => '#5c2f91',
    'Segreteria' => '#00795b',
    'Scuola/istituto' => '#a3540a',
  ];

  /**
   * Strutture dell'organigramma: quelle scelte, o tutte le pubblicate.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Strutture pubblicate, per nid.
   */
  public static function strutture(): array {
    $tutte = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
    $scelte = array_filter(\Drupal::config('custom_config_keryx.settings')->get('organigramma_strutture') ?? []);
    return $scelte ? array_intersect_key($tutte, array_flip($scelte)) : $tutte;
  }

  /**
   * Strutture pubblicate non incluse nell'organigramma (solo con una scelta salvata).
   *
   * @return string[]
   *   Titoli.
   */
  public static function escluse(): array {
    if (!array_filter(\Drupal::config('custom_config_keryx.settings')->get('organigramma_strutture') ?? [])) {
      return [];
    }
    $tutte = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
    $titoli = array_map(fn($n) => $n->label(), array_diff_key($tutte, self::strutture()));
    natcasesort($titoli);
    return array_values($titoli);
  }

  /**
   * Organi e uffici previsti dalla norma che non risultano tra le strutture pubblicate.
   *
   * @return array
   *   titolo => norma.
   */
  public static function mancanti(): array {
    $strutture = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'struttura_organizzativa', 'status' => 1]);
    $mancanti = [];
    foreach (self::PREVISTI as $titolo => [$espressione, $norma]) {
      $trovata = FALSE;
      foreach ($strutture as $struttura) {
        if (preg_match($espressione, $struttura->label())) {
          $trovata = TRUE;
          break;
        }
      }
      if (!$trovata) {
        $mancanti[$titolo] = $norma;
      }
    }
    return $mancanti;
  }

  /**
   * Albero delle strutture.
   *
   * @return array
   *   ['centro' => nodo|null, 'lati' => [nid...], 'figli' => [nid => [nid...]], 'nodi' => [nid => nodo]].
   */
  public static function albero(): array {
    $nodi = self::strutture();
    $tipo = fn(NodeInterface $n) => $n->get('field_tipologia_struttura')->entity?->label() ?? '';
    uasort($nodi, fn($a, $b) => strnatcasecmp($a->label(), $b->label()));

    // Padre: la prima struttura dell'organigramma risalendo "Dipende da".
    $padre = [];
    foreach ($nodi as $nid => $nodo) {
      $padre[$nid] = NULL;
      $visti = [$nid => TRUE];
      $su = $nodo->get('field_struttura_organizzativa')->entity;
      while ($su && !isset($visti[$su->id()])) {
        if (isset($nodi[$su->id()])) {
          $padre[$nid] = (int) $su->id();
          break;
        }
        $visti[$su->id()] = TRUE;
        $su = $su->get('field_struttura_organizzativa')->entity;
      }
    }
    $radici = array_keys(array_filter($padre, fn($p) => $p === NULL));

    // Al centro la dirigenza (la struttura "Dirigenza scolastica" senza padre, non lo staff).
    $centro = NULL;
    foreach ($radici as $nid) {
      if ($tipo($nodi[$nid]) === 'Dirigenza scolastica' && !$centro) {
        $centro = $nid;
      }
    }
    foreach ($radici as $nid) {
      if ($tipo($nodi[$nid]) === 'Dirigenza scolastica' && !preg_match('/staff|collaborator/i', $nodi[$nid]->label())) {
        $centro = $nid;
        break;
      }
    }

    $figli = array_fill_keys(array_keys($nodi), []);
    foreach ($padre as $nid => $p) {
      if ($p !== NULL) {
        $figli[$p][] = $nid;
      }
    }
    // Organi collegiali che "dipendono" dalla dirigenza: ai lati, non sotto. Il Consiglio
    // di istituto non dipende dal Dirigente (D.Lgs. 297/1994, artt. 8 e 10).
    if ($centro !== NULL) {
      foreach ($figli[$centro] as $i => $f) {
        if ($tipo($nodi[$f]) === 'Organo collegiale') {
          unset($figli[$centro][$i]);
          $radici[] = $f;
        }
      }
      $figli[$centro] = array_values($figli[$centro]);
    }
    // Radici: organi collegiali ai lati della dirigenza, il resto sotto la dirigenza.
    $lati = [];
    foreach ($radici as $nid) {
      if ($nid === $centro) {
        continue;
      }
      if ($tipo($nodi[$nid]) === 'Organo collegiale' || $centro === NULL) {
        $lati[] = $nid;
      }
      else {
        $figli[$centro][] = $nid;
      }
    }
    // Sotto la dirigenza: prima chi ha figli a destra (es. DSGA), le strutture semplici a sinistra.
    if ($centro !== NULL) {
      usort($figli[$centro], fn($a, $b) => [(bool) $figli[$a], $tipo($nodi[$a]), $nodi[$a]->label()] <=> [(bool) $figli[$b], $tipo($nodi[$b]), $nodi[$b]->label()]);
    }

    return ['centro' => $centro, 'lati' => $lati, 'figli' => $figli, 'nodi' => $nodi];
  }

  /**
   * Render array: grafico SVG e versione testuale.
   */
  public static function build(): array {
    $albero = self::albero();
    $cache = (new CacheableMetadata())
      ->addCacheTags(['node_list:struttura_organizzativa'])
      ->addCacheableDependency(\Drupal::config('custom_config_keryx.settings'))
      ->addCacheableDependency(\Drupal::config('system.site'));

    if (!$albero['nodi']) {
      $build = [];
      $cache->applyTo($build);
      return $build;
    }

    $scuola = \Drupal::config('system.site')->get('name');
    $markup = '<div class="container-xxl my-4 custom-config-keryx-organigramma">'
      . '<p>Rappresentazione grafica dell\'organizzazione dell\'Istituto (art. 13, c. 1, lett. c, D.Lgs. 33/2013; <a href="https://www.anticorruzione.it/-/delibera-n.-495-del-25-settembre-2024">schema ANAC art. 13</a>, delibera n. 495/2024). Ogni riquadro porta alla scheda della struttura, con responsabile, competenze e contatti. Sotto il grafico c\'è la versione testuale accessibile.</p>'
      . self::svg($albero, $scuola)
      . '<h3 class="h5 mt-4" id="organigramma-testo">Organigramma - versione testuale</h3>'
      . self::testo($albero)
      . '</div>';

    // Markup già sicuro (testi passati da Html::escape): #markup da solo toglierebbe l'SVG.
    $build = ['#markup' => Markup::create($markup), '#weight' => 50];
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Grafico SVG.
   */
  protected static function svg(array $albero, string $scuola): string {
    $nodi = $albero['nodi'];
    $figli = $albero['figli'];
    $pos = [];
    $linee = [];

    // Larghezza del sottoalbero: in colonna se tutti i figli sono foglie.
    $colonna = fn($nid) => $figli[$nid] && !array_filter($figli[$nid], fn($f) => $figli[$f]);
    $larghezza = function ($nid) use (&$larghezza, $figli, $colonna) {
      if (!$figli[$nid]) {
        return self::L;
      }
      if ($colonna($nid)) {
        return self::L + self::RIENTRO;
      }
      $somma = array_sum(array_map($larghezza, $figli[$nid])) + self::SPAZIO_X * (count($figli[$nid]) - 1);
      return max(self::L, $somma);
    };
    $altezza = function ($nid) use (&$altezza, $figli, $colonna) {
      if (!$figli[$nid]) {
        return self::A;
      }
      if ($colonna($nid)) {
        return self::A + count($figli[$nid]) * (self::A / 1.4 + 14) + 6;
      }
      return self::A + self::SPAZIO_Y + max(array_map($altezza, $figli[$nid]));
    };
    // Posiziona il sottoalbero con il bordo sinistro in $x e la cima in $y.
    $posiziona = function ($nid, $x, $y) use (&$posiziona, &$pos, &$linee, $figli, $colonna, $larghezza) {
      $l = $larghezza($nid);
      if ($colonna($nid)) {
        $pos[$nid] = [$x, $y, self::L, self::A];
        $px = $x + 12;
        $yy = $y + self::A + 14;
        $h = self::A / 1.4;
        foreach ($figli[$nid] as $f) {
          $pos[$f] = [$x + self::RIENTRO, $yy, self::L, $h];
          $linee[] = [$px, $yy + $h / 2, $x + self::RIENTRO, $yy + $h / 2];
          $yy += $h + 14;
        }
        $linee[] = [$px, $y + self::A, $px, $yy - 14 - $h / 2];
        return;
      }
      $pos[$nid] = [$x + ($l - self::L) / 2, $y, self::L, self::A];
      if (!$figli[$nid]) {
        return;
      }
      $cx = $x + $l / 2;
      $ys = $y + self::A + self::SPAZIO_Y;
      $mezzo = $y + self::A + self::SPAZIO_Y / 2;
      $linee[] = [$cx, $y + self::A, $cx, $mezzo];
      $somma = array_sum(array_map($larghezza, $figli[$nid])) + self::SPAZIO_X * (count($figli[$nid]) - 1);
      $xx = $x + ($l - $somma) / 2;
      $centri = [];
      foreach ($figli[$nid] as $f) {
        $lf = $larghezza($f);
        $posiziona($f, $xx, $ys);
        $centri[] = $pos[$f][0] + self::L / 2;
        $linee[] = [$pos[$f][0] + self::L / 2, $mezzo, $pos[$f][0] + self::L / 2, $ys];
        $xx += $lf + self::SPAZIO_X;
      }
      $linee[] = [min($cx, min($centri)), $mezzo, max($cx, max($centri)), $mezzo];
    };

    // Riga in alto: organi collegiali ai lati della dirigenza (o del nome della scuola).
    $centro = $albero['centro'];
    $lati = $albero['lati'];
    $sinistra = array_slice($lati, 0, intdiv(count($lati), 2));
    $destra = array_slice($lati, intdiv(count($lati), 2));
    $altezzaLati = $lati ? max(array_map($altezza, $lati)) : self::A;

    $tratteggi = [];
    if ($centro !== NULL) {
      // Dirigenza: riga dei lati, poi il suo sottoalbero sotto i lati.
      $sotto = $figli[$centro];
      // Sotto la dirigenza: le strutture semplici dello stesso tipo raggruppate in una
      // colonna (es. i plessi), quelle con uffici dipendenti (es. DSGA) con il loro albero.
      // Così il grafico resta stretto e leggibile anche con molte strutture.
      $tipoDi = fn($nid) => $nodi[$nid]->get('field_tipologia_struttura')->entity?->label() ?? '';
      $perTipo = [];
      foreach ($sotto as $f) {
        if (!$figli[$f]) {
          $perTipo[$tipoDi($f)][] = $f;
        }
      }
      $unita = [];
      $fatti = [];
      foreach ($sotto as $f) {
        if ($figli[$f]) {
          $unita[] = ['nodo', $f];
        }
        elseif (!isset($fatti[$tipoDi($f)])) {
          $fatti[$tipoDi($f)] = TRUE;
          $membri = $perTipo[$tipoDi($f)];
          $unita[] = count($membri) > 1 ? ['gruppo', $membri] : ['nodo', $membri[0]];
        }
      }
      $lUnita = fn($u) => $u[0] === 'gruppo' ? self::L + self::RIENTRO : $larghezza($u[1]);
      $lSotto = $unita ? array_sum(array_map($lUnita, $unita)) + self::SPAZIO_X * (count($unita) - 1) : 0;
      $lSinistra = array_sum(array_map($larghezza, $sinistra)) + self::SPAZIO_X * count($sinistra);
      $lDestra = array_sum(array_map($larghezza, $destra)) + self::SPAZIO_X * count($destra);
      $cx = max($lSinistra + self::L / 2, $lSotto / 2);
      $larghezzaTot = max($cx + self::L / 2 + $lDestra, $cx + $lSotto / 2);
      $pos[$centro] = [$cx - self::L / 2, 0, self::L, self::A];
      $xx = $cx - self::L / 2;
      foreach (array_reverse($sinistra) as $nid) {
        $xx -= self::SPAZIO_X + $larghezza($nid);
        $posiziona($nid, $xx, 0);
        $tratteggi[] = [$pos[$nid][0] + self::L, self::A / 2, $xx + $larghezza($nid) + self::SPAZIO_X, self::A / 2];
      }
      $xx = $cx + self::L / 2;
      foreach ($destra as $nid) {
        $tratteggi[] = [$xx, self::A / 2, $xx + self::SPAZIO_X, self::A / 2];
        $xx += self::SPAZIO_X;
        $posiziona($nid, $xx, 0);
        $xx += $larghezza($nid);
      }
      if ($sotto) {
        $ys = ($lati ? $altezzaLati : self::A) + self::SPAZIO_Y;
        $mezzo = $ys - self::SPAZIO_Y / 2;
        $linee[] = [$cx, self::A, $cx, $mezzo];
        $xx = $cx - $lSotto / 2;
        $centri = [];
        foreach ($unita as [$genere, $membri]) {
          if ($genere === 'gruppo') {
            // Strutture semplici dello stesso tipo (es. i plessi): in colonna.
            $px = $xx + 12;
            $yy = $ys;
            $hh = self::A / 1.4;
            foreach ($membri as $f) {
              $pos[$f] = [$xx + self::RIENTRO, $yy, self::L, $hh];
              $linee[] = [$px, $yy + $hh / 2, $xx + self::RIENTRO, $yy + $hh / 2];
              $yy += $hh + 14;
            }
            $linee[] = [$px, $mezzo, $px, $yy - 14 - $hh / 2];
            $centri[] = $px;
            $xx += self::L + self::RIENTRO + self::SPAZIO_X;
          }
          else {
            $posiziona($membri, $xx, $ys);
            $centri[] = $pos[$membri][0] + self::L / 2;
            $linee[] = [$pos[$membri][0] + self::L / 2, $mezzo, $pos[$membri][0] + self::L / 2, $ys];
            $xx += $larghezza($membri) + self::SPAZIO_X;
          }
        }
        $linee[] = [min($cx, min($centri)), $mezzo, max($cx, max($centri)), $mezzo];
      }
    }
    else {
      $xx = 0;
      foreach ($lati as $nid) {
        $posiziona($nid, $xx, 0);
        $xx += $larghezza($nid) + self::SPAZIO_X;
      }
    }

    // Riquadri e limiti del disegno.
    $minX = min(array_map(fn($p) => $p[0], $pos));
    $maxX = max(array_map(fn($p) => $p[0] + $p[2], $pos));
    $maxY = max(array_map(fn($p) => $p[1] + $p[3], $pos));
    $dx = self::MARGINE - $minX;
    $w = $maxX - $minX + 2 * self::MARGINE;
    $h = $maxY + 2 * self::MARGINE;
    $dy = self::MARGINE;
    $n = fn($v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');

    $e = fn($s) => Html::escape((string) $s);
    $svg = '<div class="table-responsive"><svg role="img" aria-labelledby="organigramma-titolo organigramma-desc" viewBox="0 0 ' . $n($w) . ' ' . $n($h) . '" style="width:100%;min-width:' . min(560, (int) $w) . 'px;height:auto;max-width:' . (int) ($w * 1.1) . 'px;background:#fff;font-family:\'Titillium Web\',Arial,sans-serif">'
      . '<title id="organigramma-titolo">Organigramma - ' . $e($scuola) . '</title>'
      . '<desc id="organigramma-desc">Rappresentazione grafica della struttura organizzativa: ' . $e(implode(', ', array_map(fn($x) => $x->label(), $nodi))) . '. La versione testuale accessibile segue il grafico.</desc>'
      . '<g stroke="#5d7083" stroke-width="1.5" fill="none">';
    foreach ($linee as [$x1, $y1, $x2, $y2]) {
      $svg .= '<line x1="' . $n($x1 + $dx) . '" y1="' . $n($y1 + $dy) . '" x2="' . $n($x2 + $dx) . '" y2="' . $n($y2 + $dy) . '"/>';
    }
    foreach ($tratteggi as [$x1, $y1, $x2, $y2]) {
      $svg .= '<line stroke-dasharray="5 4" x1="' . $n($x1 + $dx) . '" y1="' . $n($y1 + $dy) . '" x2="' . $n($x2 + $dx) . '" y2="' . $n($y2 + $dy) . '"/>';
    }
    $svg .= '</g>';
    foreach ($pos as $nid => [$x, $y, $lw, $lh]) {
      if (!isset($nodi[$nid])) {
        continue;
      }
      $nodo = $nodi[$nid];
      $tipo = $nodo->get('field_tipologia_struttura')->entity?->label() ?? '';
      $colore = self::COLORI[$tipo] ?? '#5d7083';
      $principale = $nid === $centro;
      $righe = self::righe($nodo->label(), $lh < self::A ? 30 : 26, $lh < self::A ? 2 : 3);
      $dimensione = $lh < self::A ? 12 : 13;
      $ty = $y + $dy + $lh / 2 - (count($righe) - 1) * ($dimensione + 2) / 2;
      $svg .= '<a href="' . $e($nodo->toUrl()->toString()) . '" tabindex="-1">'
        . '<title>' . $e($nodo->label() . ($tipo ? " ($tipo)" : '')) . '</title>'
        . '<rect x="' . $n($x + $dx) . '" y="' . $n($y + $dy) . '" width="' . $n($lw) . '" height="' . $n($lh) . '" rx="6" fill="' . ($principale ? $colore : '#fff') . '" stroke="' . $colore . '" stroke-width="2"/>'
        . '<text x="' . $n($x + $dx + $lw / 2) . '" text-anchor="middle" dominant-baseline="middle" font-size="' . $dimensione . '" font-weight="600" fill="' . ($principale ? '#fff' : '#1a1a1a') . '">';
      foreach ($righe as $i => $riga) {
        $svg .= '<tspan x="' . $n($x + $dx + $lw / 2) . '" y="' . $n($ty + $i * ($dimensione + 2)) . '">' . $e($riga) . '</tspan>';
      }
      $svg .= '</text></a>';
    }
    return $svg . '</svg></div>';
  }

  /**
   * Versione testuale: elenco annidato con gli stessi collegamenti.
   */
  protected static function testo(array $albero): string {
    $nodi = $albero['nodi'];
    $figli = $albero['figli'];
    $voce = function ($nid, $nota = '') use (&$voce, $nodi, $figli) {
      $nodo = $nodi[$nid];
      $html = '<li><a href="' . Html::escape($nodo->toUrl()->toString()) . '">' . Html::escape($nodo->label()) . '</a>' . $nota;
      if ($figli[$nid]) {
        $html .= '<ul>' . implode('', array_map($voce, $figli[$nid])) . '</ul>';
      }
      return $html . '</li>';
    };
    $html = '<ul>';
    if ($albero['centro'] !== NULL) {
      $html .= $voce($albero['centro']);
    }
    if ($albero['lati']) {
      $html .= '<li>Organi collegiali<ul>' . implode('', array_map($voce, $albero['lati'])) . '</ul></li>';
    }
    return $html . '</ul>';
  }

  /**
   * Divide un titolo in righe per il riquadro.
   */
  protected static function righe(string $titolo, int $max, int $righe): array {
    $out = [''];
    foreach (preg_split('/\s+/u', trim($titolo)) as $parola) {
      $i = count($out) - 1;
      if ($out[$i] !== '' && mb_strlen($out[$i] . ' ' . $parola) > $max) {
        $out[] = $parola;
      }
      else {
        $out[$i] = ltrim($out[$i] . ' ' . $parola);
      }
    }
    if (count($out) > $righe) {
      $out = array_slice($out, 0, $righe);
      $out[$righe - 1] = mb_substr($out[$righe - 1], 0, $max - 1) . '…';
    }
    return $out;
  }

}
