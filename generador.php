<?php
/**
 * generador.php
 * CSV → MySQL SQL Generator — Versión PHP
 * Funciona standalone, sin frameworks ni dependencias.
 */

// ── Helpers ──────────────────────────────────────────────────────────────────

function sanitizeIdent(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/\s+/', '_', $s);
    $s = preg_replace('/[^a-z0-9_]/', '_', $s);
    $s = preg_replace('/^(\d)/', '_$1', $s);
    return $s ?: 'col';
}

function escapeSQL(string $val): string {
    if ($val === '' || strtolower($val) === 'null') return 'NULL';
    if (preg_match('/^(true|yes|si|sí)$/i', $val)) return '1';
    if (preg_match('/^(false|no)$/i', $val)) return '0';
    if (is_numeric($val)) return $val;
    return "'" . addslashes($val) . "'";
}

function detectType(array $values): array {
    $nonEmpty = array_filter($values, fn($v) => $v !== '' && $v !== null);
    if (empty($nonEmpty)) return ['type' => 'VARCHAR', 'length' => 255];

    $total    = count($nonEmpty);
    $datetime = $date = $time = $bool = $bigint = $int = $float = $email = 0;
    $maxLen   = 0;

    foreach ($nonEmpty as $v) {
        $s = trim((string)$v);
        $len = mb_strlen($s);
        if ($len > $maxLen) $maxLen = $len;

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $s)) $datetime++;
        elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) $date++;
        elseif (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $s)) $time++;
        if (preg_match('/^(true|false|1|0|yes|no|si|sí)$/i', $s)) $bool++;
        if (preg_match('/^-?\d{11,19}$/', $s)) $bigint++;
        elseif (preg_match('/^-?\d{1,10}$/', $s)) $int++;
        elseif (preg_match('/^-?\d+\.\d+$/', $s)) $float++;
        if (preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $s)) $email++;
    }

    $rate = fn($n) => $n / $total;
    $threshold = 0.85;

    if ($rate($datetime) >= $threshold) return ['type' => 'DATETIME'];
    if ($rate($date)     >= $threshold) return ['type' => 'DATE'];
    if ($rate($time)     >= $threshold) return ['type' => 'TIME'];
    if ($rate($bool)     >= $threshold) return ['type' => 'TINYINT', 'extra' => '(1)'];
    if ($rate($bigint)   >= $threshold) return ['type' => 'BIGINT'];
    if ($rate($int)      >= $threshold) return ['type' => 'INT'];
    if ($rate($float)    >= $threshold) return ['type' => 'DECIMAL', 'extra' => '(10,2)'];
    if ($maxLen <= 100)  return ['type' => 'VARCHAR', 'length' => 100];
    if ($maxLen <= 255)  return ['type' => 'VARCHAR', 'length' => 255];
    return ['type' => 'TEXT'];
}

function detectSeparator(string $text): string {
    $sample = substr($text, 0, 500);
    $counts = [
        ','  => substr_count($sample, ','),
        ';'  => substr_count($sample, ';'),
        "\t" => substr_count($sample, "\t"),
        '|'  => substr_count($sample, '|'),
    ];
    arsort($counts);
    return array_key_first($counts);
}

function parseCSV(string $text, string $sep = 'auto'): array {
    if ($sep === 'auto') $sep = detectSeparator($text);

    $lines   = preg_split('/\r?\n/', trim($text));
    $headers = str_getcsv(array_shift($lines), $sep);
    $headers = array_map('trim', $headers);
    $rows    = [];

    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $row = str_getcsv($line, $sep);
        $rows[] = array_map('trim', $row);
    }

    return compact('headers', 'rows');
}

function getColumnDef(array $col): string {
    $typeDef = $col['type'];
    if (in_array($col['type'], ['VARCHAR', 'CHAR'])) {
        $typeDef .= '(' . ($col['length'] ?? 255) . ')';
    } elseif (!empty($col['extra'])) {
        $typeDef .= $col['extra'];
    }

    $def = "  `{$col['name']}` {$typeDef}";
    if (!empty($col['autoIncrement'])) $def .= ' AUTO_INCREMENT';
    if (empty($col['nullable'])) $def .= ' NOT NULL';
    else $def .= ' DEFAULT NULL';
    return $def;
}

function generateCreateTable(array $columns, string $tableName, string $engine, string $charset): string {
    $colDefs = array_map('getColumnDef', $columns);
    $pks = array_filter($columns, fn($c) => !empty($c['primaryKey']));
    if ($pks) {
        $pkNames = array_map(fn($c) => "`{$c['name']}`", $pks);
        $colDefs[] = '  PRIMARY KEY (' . implode(', ', $pkNames) . ')';
    }
    return "CREATE TABLE IF NOT EXISTS `{$tableName}` (\n"
         . implode(",\n", $colDefs)
         . "\n) ENGINE={$engine} DEFAULT CHARSET={$charset};";
}

function generateInserts(array $columns, array $rows, string $tableName): string {
    if (empty($rows)) return '-- No hay datos para insertar';
    $cols = implode(', ', array_map(fn($c) => "`{$c['name']}`", $columns));
    $header = "INSERT INTO `{$tableName}` ({$cols}) VALUES";
    $batches = [];
    $batchSize = 250;

    for ($i = 0; $i < count($rows); $i += $batchSize) {
        $chunk = array_slice($rows, $i, $batchSize);
        $vals  = array_map(function($row) use ($columns) {
            $cells = array_map(fn($col, $ci) => escapeSQL($row[$ci] ?? ''), $columns, array_keys($columns));
            return '  (' . implode(', ', $cells) . ')';
        }, $chunk);
        $batches[] = $header . "\n" . implode(",\n", $vals) . ';';
    }
    return implode("\n\n", $batches);
}

function generateFullSQL(array $columns, array $rows, string $tableName, string $engine, string $charset): string {
    $ts = date('Y-m-d H:i:s');
    $divider = '-- ' . str_repeat('─', 60);
    return implode("\n", [
        $divider,
        "-- Generado por CSVSQL (PHP)",
        "-- Fecha: {$ts}",
        "-- Tabla: {$tableName}",
        "-- Filas: " . count($rows),
        $divider,
        '',
        "SET NAMES utf8mb4;",
        "SET FOREIGN_KEY_CHECKS = 0;",
        '',
        $divider,
        "-- ESTRUCTURA DE LA TABLA",
        $divider,
        '',
        generateCreateTable($columns, $tableName, $engine, $charset),
        '',
        $divider,
        "-- DATOS DE LA TABLA",
        $divider,
        '',
        generateInserts($columns, $rows, $tableName),
        '',
        "SET FOREIGN_KEY_CHECKS = 1;",
    ]);
}

// ── Request Handler ───────────────────────────────────────────────────────────

$error   = '';
$sql     = '';
$columns = [];
$headers = [];
$rows    = [];
$posted  = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted    = true;
    $rawCSV    = trim($_POST['csv_data'] ?? '');
    $tableName = sanitizeIdent($_POST['table_name'] ?? 'mi_tabla');
    $engine    = in_array($_POST['engine'] ?? '', ['InnoDB','MyISAM','MEMORY']) ? $_POST['engine'] : 'InnoDB';
    $charset   = in_array($_POST['charset'] ?? '', ['utf8mb4','utf8','latin1']) ? $_POST['charset'] : 'utf8mb4';
    $separator = $_POST['separator'] ?? 'auto';
    $sqlType   = $_POST['sql_type'] ?? 'full';

    if ($rawCSV === '') {
        $error = 'Por favor pega datos CSV.';
    } else {
        try {
            $parsed  = parseCSV($rawCSV, $separator);
            $headers = $parsed['headers'];
            $rows    = $parsed['rows'];

            // Build column definitions
            $columns = [];
            foreach ($headers as $i => $h) {
                $colValues = array_column($rows, $i);
                $det = detectType($colValues);
                $isPK = ($i === 0 && $det['type'] === 'INT');
                $columns[] = [
                    'name'          => sanitizeIdent($h),
                    'type'          => $det['type'],
                    'length'        => $det['length'] ?? null,
                    'extra'         => $det['extra'] ?? '',
                    'nullable'      => !$isPK,
                    'primaryKey'    => $isPK,
                    'autoIncrement' => $isPK,
                ];
            }

            // Override with posted column settings
            foreach ($columns as $i => &$col) {
                if (isset($_POST["col_name_{$i}"])) {
                    $col['name'] = sanitizeIdent($_POST["col_name_{$i}"]);
                }
                if (isset($_POST["col_type_{$i}"])) {
                    $col['type'] = htmlspecialchars($_POST["col_type_{$i}"]);
                }
                $col['nullable']      = isset($_POST["col_null_{$i}"]);
                $col['primaryKey']    = isset($_POST["col_pk_{$i}"]);
                $col['autoIncrement'] = isset($_POST["col_ai_{$i}"]);
            }
            unset($col);

            if ($sqlType === 'create') {
                $sql = generateCreateTable($columns, $tableName, $engine, $charset);
            } elseif ($sqlType === 'insert') {
                $sql = generateInserts($columns, $rows, $tableName);
            } else {
                $sql = generateFullSQL($columns, $rows, $tableName, $engine, $charset);
            }

            // Download trigger
            if (isset($_POST['download'])) {
                header('Content-Type: text/plain; charset=utf-8');
                header("Content-Disposition: attachment; filename=\"{$tableName}.sql\"");
                echo $sql;
                exit;
            }

        } catch (Throwable $e) {
            $error = 'Error al procesar: ' . htmlspecialchars($e->getMessage());
        }
    }
}

$MYSQL_TYPES = ['INT','BIGINT','TINYINT','SMALLINT','MEDIUMINT','DECIMAL','FLOAT','DOUBLE',
                'VARCHAR','CHAR','TEXT','MEDIUMTEXT','LONGTEXT','DATE','DATETIME','TIMESTAMP',
                'TIME','YEAR','BOOLEAN','JSON','BLOB'];

// ── HTML Output ───────────────────────────────────────────────────────────────
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>CSVSQL PHP — Generador SQL</title>
  <style>
    @import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Syne:wght@400;600;700;800&display=swap');
    :root{
      --bg:#0e0f11;--bg2:#151619;--bg3:#1c1d21;--bg4:#232428;
      --border:#2a2b30;--border2:#35363d;--text:#e8e9ee;--text2:#8b8d98;--text3:#5a5c68;
      --accent:#00e5a0;--accent2:#00b87a;--accent-bg:rgba(0,229,160,.08);
      --red:#ff4f6a;--blue:#4f8fff;--yellow:#ffc84f;--purple:#a855f7;
      --radius:6px;--radius2:10px;--font-mono:'JetBrains Mono',monospace;--font-ui:'Syne',system-ui,sans-serif;
    }
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    html{font-size:15px}
    body{background:var(--bg);color:var(--text);font-family:var(--font-ui);min-height:100vh;line-height:1.6;-webkit-font-smoothing:antialiased}
    .app{max-width:1100px;margin:0 auto;padding:2rem 1.5rem}
    .app-header{text-align:center;margin-bottom:2rem;padding-bottom:1.5rem;border-bottom:1px solid var(--border)}
    .logo{font-size:2rem;font-weight:800;letter-spacing:-.04em}.logo em{color:var(--accent);font-style:normal}
    .tagline{color:var(--text3);font-family:var(--font-mono);font-size:.8rem;margin-top:.35rem}
    .php-badge{display:inline-block;background:rgba(79,143,255,.15);color:var(--blue);border:1px solid rgba(79,143,255,.3);font-size:.7rem;font-family:var(--font-mono);padding:.2rem .6rem;border-radius:20px;margin-top:.5rem}
    .card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius2);margin-bottom:1.5rem;overflow:hidden}
    .card-head{background:var(--bg3);border-bottom:1px solid var(--border);padding:.9rem 1.25rem;display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
    .card-head h2{font-size:.95rem;font-weight:700;flex:1}
    .step-badge{font-family:var(--font-mono);font-size:.65rem;font-weight:600;color:var(--accent);background:var(--accent-bg);border:1px solid rgba(0,229,160,.2);padding:.2rem .5rem;border-radius:3px;letter-spacing:.05em}
    .card-body{padding:1.25rem}
    textarea,select,input[type=text]{width:100%;background:var(--bg3);border:1px solid var(--border2);border-radius:var(--radius);color:var(--text);font-family:var(--font-mono);font-size:.82rem;padding:.65rem .9rem;outline:none;transition:border-color .2s}
    textarea:focus,select:focus,input[type=text]:focus{border-color:var(--accent)}
    textarea{resize:vertical;min-height:180px;line-height:1.7}
    textarea::placeholder{color:var(--text3)}
    .field-group{display:flex;flex-direction:column;gap:.35rem;margin-bottom:1rem}
    .field-group label{font-size:.75rem;font-weight:600;color:var(--text2);text-transform:uppercase;letter-spacing:.06em}
    .row{display:flex;gap:1rem;flex-wrap:wrap}
    .row .field-group{flex:1;min-width:140px}
    .btn{display:inline-flex;align-items:center;gap:.4rem;font-family:var(--font-ui);font-size:.88rem;font-weight:700;padding:.55rem 1.25rem;border-radius:var(--radius);border:none;cursor:pointer;transition:all .15s;letter-spacing:-.01em;text-decoration:none}
    .btn-primary{background:var(--accent);color:#0e0f11}
    .btn-primary:hover{background:var(--accent2);transform:translateY(-1px);box-shadow:0 4px 16px rgba(0,229,160,.3)}
    .btn-secondary{background:var(--bg4);color:var(--text2);border:1px solid var(--border2)}
    .btn-secondary:hover{background:var(--bg3);color:var(--text)}
    .btn-download{background:rgba(79,143,255,.15);color:var(--blue);border:1px solid rgba(79,143,255,.3)}
    .btn-download:hover{background:rgba(79,143,255,.25)}
    .actions{display:flex;gap:.75rem;flex-wrap:wrap;margin-top:1rem}
    .error{background:rgba(255,79,106,.1);border:1px solid rgba(255,79,106,.3);color:var(--red);border-radius:var(--radius);padding:.75rem 1rem;margin-bottom:1rem;font-size:.85rem}
    .success-badge{background:var(--accent-bg);border:1px solid rgba(0,229,160,.2);color:var(--accent);border-radius:var(--radius);padding:.5rem 1rem;font-size:.82rem;font-family:var(--font-mono);margin-bottom:1rem}
    .table-wrapper{overflow:auto;max-height:380px;border:1px solid var(--border);border-radius:var(--radius)}
    .table-wrapper::-webkit-scrollbar{width:5px;height:5px}
    .table-wrapper::-webkit-scrollbar-thumb{background:var(--border2);border-radius:3px}
    table{border-collapse:collapse;width:100%;min-width:max-content;font-size:.8rem;font-family:var(--font-mono)}
    thead{position:sticky;top:0;z-index:10}
    thead th{background:var(--bg4);color:var(--text2);font-weight:600;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;padding:.6rem .9rem;border-bottom:2px solid var(--accent);border-right:1px solid var(--border);white-space:nowrap}
    thead th:last-child{border-right:none}
    tbody tr:nth-child(odd){background:var(--bg2)}
    tbody tr:nth-child(even){background:var(--bg3)}
    tbody tr:hover{background:var(--accent-bg)}
    tbody td{padding:.45rem .9rem;border-right:1px solid var(--border);border-bottom:1px solid var(--border);color:var(--text);white-space:nowrap}
    tbody td:last-child{border-right:none}
    .col-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:.75rem}
    .col-card{background:var(--bg3);border:1px solid var(--border);border-radius:var(--radius);padding:.85rem;display:flex;flex-direction:column;gap:.6rem}
    .col-label{font-family:var(--font-mono);font-size:.78rem;font-weight:600;color:var(--accent);margin-bottom:.2rem}
    .col-card select,.col-card input[type=text]{font-size:.78rem;padding:.35rem .6rem}
    .checks{display:flex;gap:.75rem;flex-wrap:wrap}
    .checks label{font-size:.75rem;color:var(--text2);display:flex;align-items:center;gap:.3rem;cursor:pointer;white-space:nowrap}
    .checks input[type=checkbox]{accent-color:var(--accent)}
    .sql-tabs{display:flex;border:1px solid var(--border);border-radius:var(--radius);overflow:hidden;width:fit-content;margin-bottom:1rem}
    .sql-tab-label{display:inline-block;background:var(--bg3);color:var(--text2);font-size:.8rem;font-weight:600;padding:.4rem 1rem;cursor:pointer;border-right:1px solid var(--border);transition:all .15s}
    .sql-tab-label:last-child{border-right:none}
    .sql-tab-radio:checked+.sql-tab-label{background:var(--accent-bg);color:var(--accent)}
    .sql-tab-radio{display:none}
    pre{background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);padding:1.25rem;overflow:auto;max-height:460px;font-family:var(--font-mono);font-size:.8rem;line-height:1.8;color:var(--text2);white-space:pre}
    pre::-webkit-scrollbar{width:5px;height:5px}
    pre::-webkit-scrollbar-thumb{background:var(--border2);border-radius:3px}
    .kw{color:#ff79c6;font-weight:600}.str{color:#f1fa8c}.num{color:var(--purple)}.cmt{color:var(--text3);font-style:italic}.col2{color:#8be9fd}
    footer{text-align:center;color:var(--text3);font-size:.75rem;font-family:var(--font-mono);padding:2rem 0 1rem;border-top:1px solid var(--border);margin-top:2rem}
    @media(max-width:640px){.row{flex-direction:column}.actions{flex-direction:column}.col-grid{grid-template-columns:1fr}}
  </style>
</head>
<body>
<div class="app">
  <header class="app-header">
    <div class="logo">CSV<em>SQL</em></div>
    <p class="tagline">Pega datos CSV o de Excel · Configura · Genera SQL para MySQL</p>
    <span class="php-badge">PHP Edition</span>
  </header>

  <?php if ($error): ?>
    <div class="error">⚠ <?= $error ?></div>
  <?php endif; ?>

  <form method="POST" action="">

    <!-- PASO 1: DATOS -->
    <div class="card">
      <div class="card-head">
        <span class="step-badge">01</span>
        <h2>Datos CSV / Excel</h2>
      </div>
      <div class="card-body">
        <div class="field-group">
          <label>Pega tus datos aquí</label>
          <textarea name="csv_data" placeholder="id,nombre,email,edad&#10;1,Ana López,ana@email.com,28&#10;2,Carlos Ruiz,carlos@email.com,35"><?= htmlspecialchars($_POST['csv_data'] ?? '') ?></textarea>
        </div>
        <div class="row">
          <div class="field-group">
            <label>Separador</label>
            <select name="separator">
              <option value="auto" <?= ($_POST['separator']??'auto')==='auto'?'selected':'' ?>>Auto-detectar</option>
              <option value="," <?= ($_POST['separator']??'')==','?'selected':'' ?>>Coma (,)</option>
              <option value=";" <?= ($_POST['separator']??'')==';'?'selected':'' ?>>Punto y coma (;)</option>
              <option value="	" <?= ($_POST['separator']??'')=="\t"?'selected':'' ?>>Tabulación</option>
              <option value="|" <?= ($_POST['separator']??'')==='|'?'selected':'' ?>>Pipe (|)</option>
            </select>
          </div>
          <div class="field-group">
            <label>Nombre de la tabla</label>
            <input type="text" name="table_name" value="<?= htmlspecialchars($_POST['table_name'] ?? 'mi_tabla') ?>" placeholder="nombre_tabla"/>
          </div>
          <div class="field-group">
            <label>Motor</label>
            <select name="engine">
              <option value="InnoDB" <?= ($_POST['engine']??'InnoDB')==='InnoDB'?'selected':'' ?>>InnoDB</option>
              <option value="MyISAM" <?= ($_POST['engine']??'')==='MyISAM'?'selected':'' ?>>MyISAM</option>
              <option value="MEMORY" <?= ($_POST['engine']??'')==='MEMORY'?'selected':'' ?>>MEMORY</option>
            </select>
          </div>
          <div class="field-group">
            <label>Charset</label>
            <select name="charset">
              <option value="utf8mb4" <?= ($_POST['charset']??'utf8mb4')==='utf8mb4'?'selected':'' ?>>utf8mb4</option>
              <option value="utf8" <?= ($_POST['charset']??'')==='utf8'?'selected':'' ?>>utf8</option>
              <option value="latin1" <?= ($_POST['charset']??'')==='latin1'?'selected':'' ?>>latin1</option>
            </select>
          </div>
        </div>
        <div class="actions">
          <button type="submit" class="btn btn-primary">⟳ Procesar datos</button>
        </div>
      </div>
    </div>

    <?php if ($posted && !$error && !empty($headers)): ?>

    <!-- PASO 2: CONFIGURAR COLUMNAS -->
    <div class="card">
      <div class="card-head">
        <span class="step-badge">02</span>
        <h2>Configurar Columnas</h2>
        <span style="font-family:var(--font-mono);font-size:.75rem;color:var(--text3);margin-left:auto"><?= count($rows) ?> filas · <?= count($columns) ?> columnas</span>
      </div>
      <div class="card-body">
        <div class="col-grid">
          <?php foreach ($columns as $i => $col): ?>
          <div class="col-card">
            <div class="col-label">Col <?= $i + 1 ?></div>
            <div class="field-group" style="margin:0">
              <label style="font-size:.7rem">Nombre</label>
              <input type="text" name="col_name_<?= $i ?>" value="<?= htmlspecialchars($col['name']) ?>"/>
            </div>
            <div class="field-group" style="margin:0">
              <label style="font-size:.7rem">Tipo MySQL</label>
              <select name="col_type_<?= $i ?>">
                <?php foreach ($MYSQL_TYPES as $t): ?>
                <option value="<?= $t ?>" <?= $col['type']===$t?'selected':'' ?>><?= $t ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="checks">
              <label><input type="checkbox" name="col_null_<?= $i ?>" <?= $col['nullable']?'checked':'' ?>> NULL</label>
              <label><input type="checkbox" name="col_pk_<?= $i ?>" <?= $col['primaryKey']?'checked':'' ?>> PK</label>
              <label><input type="checkbox" name="col_ai_<?= $i ?>" <?= $col['autoIncrement']?'checked':'' ?>> AI</label>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- PASO 3: PREVISUALIZACIÓN -->
    <div class="card">
      <div class="card-head">
        <span class="step-badge">03</span>
        <h2>Previsualización</h2>
      </div>
      <div class="card-body">
        <div class="table-wrapper">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <?php foreach ($columns as $col): ?>
                <th><?= htmlspecialchars($col['name']) ?></th>
                <?php endforeach; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach (array_slice($rows, 0, 100) as $ri => $row): ?>
              <tr>
                <td style="color:var(--text3);text-align:center"><?= $ri + 1 ?></td>
                <?php foreach ($columns as $ci => $col): ?>
                <td><?= htmlspecialchars($row[$ci] ?? '') ?></td>
                <?php endforeach; ?>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if (count($rows) > 100): ?>
        <p style="font-size:.75rem;color:var(--text3);margin-top:.5rem;font-family:var(--font-mono)">Mostrando las primeras 100 de <?= count($rows) ?> filas.</p>
        <?php endif; ?>
      </div>
    </div>

    <!-- PASO 4: GENERAR SQL -->
    <div class="card">
      <div class="card-head">
        <span class="step-badge">04</span>
        <h2>Tipo de SQL</h2>
      </div>
      <div class="card-body">
        <div class="sql-tabs">
          <?php foreach (['full'=>'Completo','create'=>'CREATE TABLE','insert'=>'INSERT INTO'] as $val => $label): ?>
          <input class="sql-tab-radio" type="radio" name="sql_type" id="tab_<?= $val ?>" value="<?= $val ?>" <?= ($_POST['sql_type']??'full')===$val?'checked':'' ?>>
          <label class="sql-tab-label" for="tab_<?= $val ?>"><?= $label ?></label>
          <?php endforeach; ?>
        </div>

        <div class="actions">
          <button type="submit" class="btn btn-primary">⚡ Generar SQL</button>
          <button type="submit" name="download" value="1" class="btn btn-download">⬇ Descargar .sql</button>
        </div>
      </div>
    </div>

    <?php if ($sql): ?>
    <!-- RESULTADO SQL -->
    <div class="card">
      <div class="card-head">
        <span class="step-badge">✓</span>
        <h2>SQL Generado</h2>
        <span style="font-family:var(--font-mono);font-size:.72rem;color:var(--text3);margin-left:auto">
          <?= htmlspecialchars(sanitizeIdent($_POST['table_name'] ?? 'mi_tabla')) ?>.sql
        </span>
      </div>
      <div class="card-body">
        <pre><?php
          $highlighted = htmlspecialchars($sql);
          $keywords = ['SELECT','INSERT','INTO','VALUES','CREATE','TABLE','IF','NOT','EXISTS',
            'PRIMARY','KEY','AUTO_INCREMENT','DEFAULT','NULL','ENGINE','CHARSET','SET','FOREIGN',
            'INT','BIGINT','TINYINT','SMALLINT','MEDIUMINT','VARCHAR','CHAR','TEXT','MEDIUMTEXT',
            'LONGTEXT','DATE','DATETIME','TIMESTAMP','TIME','DECIMAL','FLOAT','DOUBLE',
            'BOOLEAN','JSON','BLOB','UNSIGNED','COLLATE'];
          // Highlight comments
          $highlighted = preg_replace('/(--[^\n]*)/', '<span class="cmt">$1</span>', $highlighted);
          // Highlight strings
          $highlighted = preg_replace("/&#039;([^&#039;]*)&#039;/", "<span class=\"str\">'$1'</span>", $highlighted);
          // Highlight numbers
          $highlighted = preg_replace('/\b(\d+(?:\.\d+)?)\b/', '<span class="num">$1</span>', $highlighted);
          // Highlight keywords
          $highlighted = preg_replace(
            '/\b(' . implode('|', $keywords) . ')\b/',
            '<span class="kw">$1</span>',
            $highlighted
          );
          // Highlight backtick identifiers
          $highlighted = preg_replace('/`([^`]+)`/', "<span class=\"col2\">`$1`</span>", $highlighted);
          echo $highlighted;
        ?></pre>
      </div>
    </div>
    <?php endif; ?>

    <?php endif; ?>

  </form>

  <footer>CSVSQL PHP · Sin dependencias externas · <?= date('Y') ?></footer>
</div>
</body>
</html>
