<?php

function getFiltroPais($paisParam) {
    if (strtoupper(trim($paisParam)) === 'TODOS' || empty($paisParam)) {
        return array('sql' => '1=1', 'tipos' => '', 'params' => array());
    }
    $paises = array_filter(array_map('trim', explode(',', $paisParam)));
    $marcas = implode(',', array_fill(0, count($paises), '?'));
    return array(
        'sql' => "pais IN ($marcas)",
        'tipos' => str_repeat('s', count($paises)),
        'params' => $paises
    );
}

function agentesFinalCierre($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT fecha, valor_final
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
              AND archivo = 'REAL_MES' AND concepto = 'AGENTES FINAL TOTAL'
              AND valor_final IS NOT NULL
            ORDER BY fecha";

    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($desde, $hasta)));
    if ($filas === false || count($filas) === 0) return null;

    $porMes = array();
    foreach ($filas as $f) {
        $porMes[substr($f['fecha'], 0, 7)] = (float)$f['valor_final'];
    }
    return array_sum($porMes) / count($porMes);
}

// Suma y promedio por archivo y concepto, para un país y rango de fechas
function obtenerTotales($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT archivo, concepto,
                   SUM(valor_final) AS suma,
                   AVG(valor_final) AS promedio
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
            GROUP BY archivo, concepto";

    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($desde, $hasta)));
    if ($filas === false) return false;

    $totales = array();
    foreach ($filas as $f) {
        $archivo  = strtoupper(trim($f['archivo']));
        $concepto = strtoupper(trim($f['concepto']));
        $totales[$archivo][$concepto] = array(
            'suma'     => (float)$f['suma'],
            'promedio' => (float)$f['promedio']
        );
    }
    
    $cierre = agentesFinalCierre($pais, $desde, $hasta);
    if ($cierre !== null && isset($totales['REAL_MES']['AGENTES FINAL TOTAL'])) {
        $totales['REAL_MES']['AGENTES FINAL TOTAL']['promedio'] = $cierre;
    }
    return $totales;
}

// Misma fecha un año antes; el 29 de febrero pasa al 28.
function mismoDiaAnioAnterior($fecha) {
    $anio = (int)substr($fecha, 0, 4) - 1;
    $mesDia = substr($fecha, 5);
    if ($mesDia === '02-29') $mesDia = '02-28';
    return $anio . '-' . $mesDia;
}

// Meses cerrados de CMU: los que tienen dato en todos los días del mes calendario (aunque el rango pedido sea parcial).
// Devuelve ['2026-09' => true, ...] o false si falla la consulta.
function mesesCmuCerrados($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT DATE_FORMAT(fecha, '%Y-%m') AS mes, COUNT(DISTINCT fecha) AS dias
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
              AND archivo = 'CMU'
            GROUP BY mes";

    $ini = date('Y-m-01', strtotime($desde));
    $fin = date('Y-m-t', strtotime($hasta));
    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($ini, $fin)));
    if ($filas === false) return false;

    $cerrados = array();
    foreach ($filas as $f) {
        if ((int)$f['dias'] >= (int)date('t', strtotime($f['mes'] . '-01'))) $cerrados[$f['mes']] = true;
    }
    return $cerrados;
}

// CMU cubre el rango pedido si todos los meses que toca están cerrados.
function cmuCubreRango($pais, $desde, $hasta) {
    $cerrados = mesesCmuCerrados($pais, $desde, $hasta);
    if ($cerrados === false) return false;
    for ($t = strtotime(date('Y-m-01', strtotime($desde))); $t <= strtotime($hasta); $t = strtotime('+1 month', $t)) {
        if (!isset($cerrados[date('Y-m', $t)])) return false;
    }
    return true;
}

// Totales del CMU completados con REAL_MES solo en los conceptos que el CMU no trae (hoy México:
// leads, inversión, matrículas y agentes; en todos los países: TP y FMP). Lo que el CMU sí tiene no se toca.
function completarCmuConReal($cmu, $real) {
    if (!is_array($real)) return $cmu;
    foreach (array('LEADS', 'INVERSION (MILLONES)', 'MATRICULAS', 'AGENTES INICIO TOTAL', 'AGENTES FINAL TOTAL', 'TP', 'FMP') as $c) {
        if (!isset($cmu[$c]) && isset($real[$c])) $cmu[$c] = $real[$c];
    }
    return $cmu;
}

// Valores diarios no nulos de un rango, por archivo, concepto y fecha: [archivo][concepto][fecha] => valor
function obtenerDiariosRango($pais, $desde, $hasta, $archivos) {
    $p = getFiltroPais($pais);
    $marcasArchivos = implode(',', array_fill(0, count($archivos), '?'));
    
    $sql = "SELECT archivo, concepto, fecha, valor_final
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
              AND archivo IN ($marcasArchivos)";

    $tipos = $p['tipos'] . "ss" . str_repeat('s', count($archivos));
    $parametros = array_merge($p['params'], array($desde, $hasta), $archivos);
    
    $filas = consultar($sql, $tipos, $parametros);
    if ($filas === false) return false;

    $diarios = array();
    foreach ($filas as $f) {
        if ($f['valor_final'] === null) continue;
        $diarios[strtoupper(trim($f['archivo']))][strtoupper(trim($f['concepto']))][$f['fecha']] = (float)$f['valor_final'];
    }
    return $diarios;
}

// Totales del rango con la misma forma que obtenerTotales() (concepto => suma/promedio),
// armados día a día. $valorDia($concepto, $fecha) devuelve el valor de ese día o null si no hay dato.
function totalizarRango($desde, $hasta, $conceptos, $valorDia) {
    $totales = array();
    foreach ($conceptos as $concepto) {
        $suma = 0.0;
        $n = 0;
        for ($t = strtotime($desde), $fin = strtotime($hasta); $t <= $fin; $t = strtotime('+1 day', $t)) {
            $v = $valorDia($concepto, date('Y-m-d', $t));
            if ($v === null) continue;
            $suma += $v;
            $n++;
        }
        if ($n > 0) $totales[$concepto] = array('suma' => $suma, 'promedio' => $suma / $n);
    }
    return $totales;
}

// ESTIMADO del rango, día a día: CMU solo en meses cerrados completos; si no, REAL_MES para los días
// anteriores a $hoy y, si no hay ninguno, BUDGET. REMUNERACIONES SOPORTE de CMU no entra: ya está en COSTO DE PERSONAL.
function obtenerTotalesEstimado($pais, $desde, $hasta, $hoy) {
    $d = obtenerDiariosRango($pais, $desde, $hasta, array('REAL_MES', 'CMU'));
    if ($d === false) return false;
    $real   = isset($d['REAL_MES']) ? $d['REAL_MES'] : array();
    $cmu    = isset($d['CMU']) ? $d['CMU'] : array();
    unset($cmu['REMUNERACIONES SOPORTE']);
    $cerrados = mesesCmuCerrados($pais, $desde, $hasta);
    if ($cerrados === false) $cerrados = array();

    $totales = totalizarRango($desde, $hasta, array_unique(array_merge(array_keys($real), array_keys($cmu))),
        function ($c, $fecha) use ($real, $cmu, $cerrados) {
            if (isset($cerrados[substr($fecha, 0, 7)]) && isset($cmu[$c][$fecha])) return $cmu[$c][$fecha];
            return isset($real[$c][$fecha]) ? $real[$c][$fecha] : null;
        });

    $cierre = agentesFinalCierre($pais, $desde, $hasta);
    if ($cierre !== null && isset($totales['AGENTES FINAL TOTAL'])) {
        $totales['AGENTES FINAL TOTAL']['promedio'] = $cierre;
    }
    return $totales;
}

function obtenerTotalesForecast($pais, $desde, $hasta) {
    $d = obtenerDiariosRango($pais, $desde, $hasta, array('BUDGET', 'FORECAST'));
    if ($d === false) return false;
    $forecast = isset($d['FORECAST']) ? $d['FORECAST'] : array();
    $budget   = isset($d['BUDGET']) ? $d['BUDGET'] : array();
    if (count($forecast) === 0) return array();

    return totalizarRango($desde, $hasta, array_unique(array_merge(array_keys($budget), array_keys($forecast))),
        function ($c, $fecha) use ($forecast, $budget) {
            $fuente = isset($forecast[$c]) ? $forecast[$c] : (isset($budget[$c]) ? $budget[$c] : array());
            return isset($fuente[$fecha]) ? $fuente[$fecha] : null;
        });
}

function obtenerTotalesMensuales($pais, $anioDesde, $anioHasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT YEAR(fecha) AS anio, MONTH(fecha) AS mes, archivo, concepto,
                   SUM(valor_final) AS suma,
                   AVG(valor_final) AS promedio
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
            GROUP BY anio, mes, archivo, concepto";

    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array("$anioDesde-01-01", "$anioHasta-12-31")));
    if ($filas === false) return false;

    $totales = array();
    foreach ($filas as $f) {
        $archivo  = strtoupper(trim($f['archivo']));
        $concepto = strtoupper(trim($f['concepto']));
        $totales[(int)$f['anio']][(int)$f['mes']][$archivo][$concepto] = array(
            'suma'     => (float)$f['suma'],
            'promedio' => (float)$f['promedio']
        );
    }
    return $totales;
}

// Leads por día, separados por archiv
function obtenerLeadsDiarios($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT archivo, fecha, DAY(fecha) AS dia, SUM(valor_final) AS leads
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
              AND UPPER(TRIM(concepto)) = 'LEADS'
            GROUP BY archivo, fecha
            ORDER BY fecha";

    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($desde, $hasta)));
    if ($filas === false) return false;

    $serie = array();
    foreach ($filas as $f) {
        $archivo = strtoupper(trim($f['archivo']));
        $serie[$archivo][] = array(
            'fecha' => $f['fecha'],
            'dia'   => (int)$f['dia'],
            'leads' => (float)$f['leads']
        );
    }
    return $serie;
}

// Países, archivos y rango de fechas con datos. Recorre toda la tabla, así que se hace en una sola
// consulta y se guarda en caché unos minutos (los datos solo cambian cuando se corre una carga).
define('FILTROS_CACHE_TTL', 15 * 60);

function obtenerFiltros() {
    $cache = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'portal_ejecutivo_filtros.json';
    if (is_file($cache) && (time() - filemtime($cache)) < FILTROS_CACHE_TTL) {
        $r = json_decode((string)@file_get_contents($cache), true);
        if (is_array($r)) return $r;
    }

    $paisesPermitidos = array('ARGENTINA', 'COLOMBIA', 'DIPLOMADOS', 'DOMINICANA', 'ECUADOR', 'MEXICO', 'PERU', 'USA');
    $filas = consultar("SELECT pais, archivo, MIN(fecha) AS desde, MAX(fecha) AS hasta
                        FROM datos_cac_dia
                        WHERE valor_final > 0
                        GROUP BY pais, archivo");

    $r = array('paises' => array(), 'conceptos' => array(), 'archivos' => array(), 'rango' => array('desde' => null, 'hasta' => null));
    if ($filas === false) { $r['rango'] = null; return $r; } // sin caché: se reintenta en la próxima llamada

    $paises = array();
    $archivos = array();
    foreach ($filas as $f) {
        if (in_array(strtoupper(trim($f['pais'])), $paisesPermitidos, true)) $paises[$f['pais']] = true;
        $archivos[$f['archivo']] = true;
        if ($r['rango']['desde'] === null || $f['desde'] < $r['rango']['desde']) $r['rango']['desde'] = $f['desde'];
        if ($r['rango']['hasta'] === null || $f['hasta'] > $r['rango']['hasta']) $r['rango']['hasta'] = $f['hasta'];
    }
    $r['paises'] = array_keys($paises);
    $r['archivos'] = array_keys($archivos);
    sort($r['paises']);
    sort($r['archivos']);

    $tmp = $cache . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($r)) !== false) @rename($tmp, $cache);
    return $r;
}

function obtenerTotalesDiarios($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT fecha, archivo, concepto,
                   SUM(valor_final) AS suma,
                   AVG(valor_final) AS promedio
            FROM datos_cac_dia
            WHERE {$p['sql']} AND fecha BETWEEN ? AND ?
            GROUP BY fecha, archivo, concepto";

    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($desde, $hasta)));
    if ($filas === false) return false;

    $totales = array();
    foreach ($filas as $f) {
        $fecha    = $f['fecha'];
        $archivo  = strtoupper(trim($f['archivo']));
        $concepto = strtoupper(trim($f['concepto']));
        
        $totales[$fecha][$archivo][$concepto] = array(
            'suma'     => (float)$f['suma'],
            'promedio' => (float)$f['promedio']
        );
    }
    return $totales;
}

// Última fecha con dato (no nulo) en REAL_MES, por país y concepto: [pais][concepto] => 'Y-m-d'
// Solo mira los últimos 13 meses y nunca después de ayer (hay conceptos cargados por adelantado hasta fin de mes/año).
function obtenerUltimasFechasReal($pais) {
    $p = getFiltroPais($pais);
    $sql = "SELECT pais, concepto, MAX(fecha) AS fecha
            FROM datos_cac_dia
            WHERE {$p['sql']} AND archivo = 'REAL_MES'
              AND valor_final IS NOT NULL
              AND fecha BETWEEN DATE_SUB(CURDATE(), INTERVAL 13 MONTH) AND DATE_SUB(CURDATE(), INTERVAL 1 DAY)
            GROUP BY pais, concepto";

    $filas = consultar($sql, $p['tipos'], $p['params']);
    if ($filas === false) return false;

    $fechas = array();
    foreach ($filas as $f) {
        $fechas[strtoupper(trim($f['pais']))][strtoupper(trim($f['concepto']))] = $f['fecha'];
    }
    return $fechas;
}

function obtenerPaisesActivos($pais, $desde, $hasta) {
    $p = getFiltroPais($pais);
    $sql = "SELECT DISTINCT pais FROM datos_cac_dia WHERE {$p['sql']} AND fecha BETWEEN ? AND ?";
    $filas = consultar($sql, $p['tipos'] . "ss", array_merge($p['params'], array($desde, $hasta)));
    $res = array();
    if ($filas) {
        foreach ($filas as $f) {
            $res[] = strtoupper(trim($f['pais']));
        }
    }
    return $res;
}