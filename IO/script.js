/* ============================================================
   CSVSQL — script.js
   Vanilla JS · CSV/Excel → Editable Table → MySQL SQL
   ============================================================ */

// ── State ──────────────────────────────────────────────────
const state = {
  headers: [],
  rows: [],
  columns: [],   // { name, type, nullable, primaryKey, length }
  currentTab: 'full'
};

// ── DOM refs ───────────────────────────────────────────────
const $ = id => document.getElementById(id);
const csvInput        = $('csv-input');
const btnParse        = $('btn-parse');
const btnSample       = $('btn-sample');
const btnGenerateSQL  = $('btn-generate-sql');
const btnCopySQL      = $('btn-copy-sql');
const btnDownloadSQL  = $('btn-download-sql');
const separatorSel    = $('separator');
const tableNameInput  = $('table-name');
const engineSel       = $('engine');
const charsetSel      = $('charset');
const columnsConfig   = $('columns-config');
const tableWrapper    = $('table-wrapper');
const sqlCode         = $('sql-code');
const rowCount        = $('row-count');

// ── Sections ───────────────────────────────────────────────
const sectionConfig   = $('section-config');
const sectionPreview  = $('section-preview');
const sectionSQL      = $('section-sql');
const generateBar     = $('generate-bar');

// ── Sample Data ────────────────────────────────────────────
const SAMPLE = `id,nombre,email,edad,salario,activo,fecha_registro,departamento
1,Ana López,ana.lopez@empresa.com,28,45000.50,true,2023-01-15,Marketing
2,Carlos Ruiz,carlos.ruiz@empresa.com,35,62000.00,true,2022-06-20,Ingeniería
3,María García,maria.garcia@empresa.com,42,78500.75,false,2021-03-08,Finanzas
4,Luis Hernández,luis.h@empresa.com,31,55000.00,true,2023-07-11,Marketing
5,Sandra Torres,sandra.t@empresa.com,27,41000.00,true,2024-01-03,RRHH`;

// ── Type Detection ─────────────────────────────────────────
const TYPE_PATTERNS = {
  INT:      /^-?\d{1,10}$/,
  BIGINT:   /^-?\d{11,19}$/,
  FLOAT:    /^-?\d+\.\d+$/,
  BOOLEAN:  /^(true|false|1|0|yes|no|si|sí)$/i,
  DATE:     /^\d{4}-\d{2}-\d{2}$/,
  DATETIME: /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/,
  TIME:     /^\d{2}:\d{2}(:\d{2})?$/,
  EMAIL:    /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
};

function detectType(values) {
  const nonEmpty = values.filter(v => v !== '' && v !== null && v !== undefined);
  if (nonEmpty.length === 0) return { type: 'VARCHAR', length: 255 };

  const checks = {
    DATETIME: 0, DATE: 0, TIME: 0, BOOLEAN: 0,
    INT: 0, BIGINT: 0, FLOAT: 0, EMAIL: 0
  };

  for (const v of nonEmpty) {
    const s = String(v).trim();
    for (const [t, rx] of Object.entries(TYPE_PATTERNS)) {
      if (rx.test(s)) checks[t]++;
    }
  }

  const rate = t => checks[t] / nonEmpty.length;
  const threshold = 0.85;

  if (rate('DATETIME') >= threshold) return { type: 'DATETIME' };
  if (rate('DATE') >= threshold)     return { type: 'DATE' };
  if (rate('TIME') >= threshold)     return { type: 'TIME' };
  if (rate('BOOLEAN') >= threshold)  return { type: 'TINYINT', extra: '(1)' };
  if (rate('BIGINT') >= threshold)   return { type: 'BIGINT' };
  if (rate('INT') >= threshold)      return { type: 'INT' };
  if (rate('FLOAT') >= threshold)    return { type: 'DECIMAL', extra: '(10,2)' };
  if (rate('EMAIL') >= threshold)    return { type: 'VARCHAR', length: 255 };

  const maxLen = Math.max(...nonEmpty.map(v => String(v).length));
  if (maxLen <= 50)  return { type: 'VARCHAR', length: 100 };
  if (maxLen <= 255) return { type: 'VARCHAR', length: 255 };
  return { type: 'TEXT' };
}

function getTypeBadgeClass(type) {
  if (['INT','BIGINT','TINYINT'].includes(type)) return 'type-int';
  if (['DECIMAL','FLOAT','DOUBLE'].includes(type)) return 'type-float';
  if (['DATE','DATETIME','TIME','TIMESTAMP'].includes(type)) return 'type-date';
  if (type === 'BOOLEAN') return 'type-bool';
  return 'type-varchar';
}

// ── CSV Parsing ────────────────────────────────────────────
function detectSeparator(text) {
  const sel = separatorSel.value;
  if (sel !== 'auto') return sel === '\\t' ? '\t' : sel;

  const sample = text.slice(0, 500);
  const counts = {
    ',': (sample.match(/,/g) || []).length,
    ';': (sample.match(/;/g) || []).length,
    '\t': (sample.match(/\t/g) || []).length,
    '|': (sample.match(/\|/g) || []).length,
  };
  return Object.entries(counts).sort((a,b) => b[1]-a[1])[0][0];
}

function parseCSV(text) {
  const sep = detectSeparator(text);
  const lines = text.trim().split(/\r?\n/);
  if (lines.length < 2) throw new Error('Se necesitan al menos 2 filas (encabezado + datos)');

  function parseLine(line) {
    const result = [];
    let cur = '', inQ = false;
    for (let i = 0; i < line.length; i++) {
      const c = line[i];
      if (c === '"') {
        if (inQ && line[i+1] === '"') { cur += '"'; i++; }
        else inQ = !inQ;
      } else if (c === sep && !inQ) {
        result.push(cur.trim()); cur = '';
      } else {
        cur += c;
      }
    }
    result.push(cur.trim());
    return result;
  }

  const headers = parseLine(lines[0]).map(h => h.replace(/^["']|["']$/g, '').trim());
  const rows = lines.slice(1)
    .filter(l => l.trim())
    .map(l => parseLine(l).map(v => v.replace(/^["']|["']$/g, '').trim()));

  return { headers, rows };
}

// ── Sanitize SQL identifier ────────────────────────────────
function sanitizeIdent(s) {
  return s.trim()
    .toLowerCase()
    .replace(/\s+/g, '_')
    .replace(/[^a-z0-9_]/g, '_')
    .replace(/^(\d)/, '_$1')
    || 'col';
}

// ── Build Column Cards ─────────────────────────────────────
function buildColumnCards() {
  columnsConfig.innerHTML = '';
  state.columns.forEach((col, i) => {
    const colValues = state.rows.map(r => r[i]);
    const detected = detectType(colValues);
    col.type    = col.type    || detected.type;
    col.length  = col.length  || detected.length;
    col.extra   = col.extra   || detected.extra || '';
    col.nullable    = col.nullable    ?? true;
    col.primaryKey  = col.primaryKey  ?? (i === 0 && detected.type === 'INT');
    col.autoIncrement = col.autoIncrement ?? (i === 0 && detected.type === 'INT');

    const badgeClass = getTypeBadgeClass(col.type);
    const types = ['INT','BIGINT','DECIMAL','FLOAT','DOUBLE','TINYINT',
                   'CHAR','VARCHAR','TEXT','MEDIUMTEXT','LONGTEXT',
                   'DATE','DATETIME','TIMESTAMP','TIME','YEAR',
                   'BOOLEAN','JSON','BLOB'];

    const card = document.createElement('div');
    card.className = 'col-card';
    card.innerHTML = `
      <div class="col-name">
        <input type="text" class="col-name-input" value="${escapeHtml(col.name)}" data-idx="${i}" />
        <span class="col-type-badge ${badgeClass}">${col.type}</span>
      </div>
      <div class="col-opts">
        <select class="col-type-sel" data-idx="${i}">
          ${types.map(t => `<option value="${t}" ${t===col.type?'selected':''}>${t}</option>`).join('')}
        </select>
        <label><input type="checkbox" class="col-null" data-idx="${i}" ${col.nullable?'checked':''}> NULL</label>
        <label><input type="checkbox" class="col-pk" data-idx="${i}" ${col.primaryKey?'checked':''}> PK</label>
        <label><input type="checkbox" class="col-ai" data-idx="${i}" ${col.autoIncrement?'checked':''}> AI</label>
      </div>
    `;
    columnsConfig.appendChild(card);
  });

  // Events
  columnsConfig.querySelectorAll('.col-name-input').forEach(el => {
    el.addEventListener('input', e => {
      state.columns[+e.target.dataset.idx].name = sanitizeIdent(e.target.value);
    });
  });
  columnsConfig.querySelectorAll('.col-type-sel').forEach(el => {
    el.addEventListener('change', e => {
      const idx = +e.target.dataset.idx;
      state.columns[idx].type = e.target.value;
      const badge = el.closest('.col-card').querySelector('.col-type-badge');
      badge.className = `col-type-badge ${getTypeBadgeClass(e.target.value)}`;
      badge.textContent = e.target.value;
    });
  });
  columnsConfig.querySelectorAll('.col-null').forEach(el => {
    el.addEventListener('change', e => { state.columns[+e.target.dataset.idx].nullable = e.target.checked; });
  });
  columnsConfig.querySelectorAll('.col-pk').forEach(el => {
    el.addEventListener('change', e => { state.columns[+e.target.dataset.idx].primaryKey = e.target.checked; });
  });
  columnsConfig.querySelectorAll('.col-ai').forEach(el => {
    el.addEventListener('change', e => { state.columns[+e.target.dataset.idx].autoIncrement = e.target.checked; });
  });
}

// ── Render Table ───────────────────────────────────────────
function renderTable() {
  const headers = state.columns.map(c => c.name);
  let html = `<table class="data-table"><thead><tr>
    <th class="th-row-num">#</th>
    ${headers.map(h => `<th>${escapeHtml(h)}</th>`).join('')}
  </tr></thead><tbody>`;

  state.rows.forEach((row, ri) => {
    html += `<tr>
      <td class="row-num">${ri + 1}</td>
      ${row.map((cell, ci) => `<td contenteditable="true" data-row="${ri}" data-col="${ci}">${escapeHtml(cell)}</td>`).join('')}
    </tr>`;
  });

  html += '</tbody></table>';
  tableWrapper.innerHTML = html;
  rowCount.textContent = `${state.rows.length} filas · ${state.columns.length} cols`;

  // Live editing
  tableWrapper.querySelectorAll('td[contenteditable]').forEach(td => {
    td.addEventListener('blur', e => {
      const r = +e.target.dataset.row;
      const c = +e.target.dataset.col;
      state.rows[r][c] = e.target.textContent.trim();
    });
  });
}

// ── SQL Generation ─────────────────────────────────────────
const MYSQL_RESERVED = new Set(['ADD','ALL','ALTER','ANALYZE','AND','AS','ASC','AUTO_INCREMENT',
  'BEFORE','BETWEEN','BIGINT','BINARY','BY','CALL','CASCADE','CASE','CHANGE','CHAR','CHECK',
  'COLLATE','COLUMN','CONDITION','CONSTRAINT','CONTINUE','CONVERT','CREATE','CROSS',
  'CURRENT_DATE','CURRENT_TIME','CURRENT_TIMESTAMP','CURRENT_USER','CURSOR','DATABASE',
  'DATABASES','DAY_HOUR','DAY_MICROSECOND','DAY_MINUTE','DAY_SECOND','DEC','DECIMAL','DECLARE',
  'DEFAULT','DELAYED','DELETE','DESC','DESCRIBE','DISTINCT','DISTINCTROW','DIV','DOUBLE','DROP',
  'DUAL','EACH','ELSE','ELSEIF','ENCLOSED','ESCAPED','EXISTS','EXIT','EXPLAIN','FALSE','FETCH',
  'FLOAT','FOR','FORCE','FOREIGN','FROM','FULLTEXT','GENERATED','GET','GRANT','GROUP','HAVING',
  'HIGH_PRIORITY','HOUR_MICROSECOND','HOUR_MINUTE','HOUR_SECOND','IF','IGNORE','IN','INDEX',
  'INFILE','INNER','INOUT','INSENSITIVE','INSERT','INT','INTEGER','INTERVAL','INTO','IO_CACHE',
  'IS','ITERATE','JOIN','KEY','KEYS','KILL','LEADING','LEAVE','LEFT','LIKE','LIMIT','LINES',
  'LOAD','LOCALTIME','LOCALTIMESTAMP','LOCK','LONG','LONGBLOB','LONGTEXT','LOOP','LOW_PRIORITY',
  'MATCH','MAXVALUE','MEDIUMBLOB','MEDIUMINT','MEDIUMTEXT','MIDDLEINT','MINUTE_MICROSECOND',
  'MINUTE_SECOND','MOD','MODIFIES','NATURAL','NOT','NO_WRITE_TO_BINLOG','NULL','NUMERIC','ON',
  'OPTIMIZE','OPTION','OPTIONALLY','OR','ORDER','OUT','OUTER','OUTFILE','OVER','PARTITION',
  'PRECISION','PRIMARY','PROCEDURE','PURGE','RANGE','READ','READS','READ_WRITE','REAL',
  'REFERENCES','REGEXP','RELEASE','RENAME','REPEAT','REPLACE','REQUIRE','RESIGNAL','RESTRICT',
  'RETURN','REVOKE','RIGHT','RLIKE','ROWS','SCHEMA','SCHEMAS','SECOND_MICROSECOND','SELECT',
  'SENSITIVE','SEPARATOR','SET','SHOW','SIGNAL','SMALLINT','SPATIAL','SPECIFIC','SQL',
  'SQLEXCEPTION','SQLSTATE','SQLWARNING','SQL_BIG_RESULT','SQL_CALC_FOUND_ROWS',
  'SQL_SMALL_RESULT','SSL','STARTING','STORED','STRAIGHT_JOIN','TABLE','TERMINATED','THEN',
  'TINYBLOB','TINYINT','TINYTEXT','TO','TRAILING','TRIGGER','TRUE','UNDO','UNION','UNIQUE',
  'UNLOCK','UNSIGNED','UPDATE','USAGE','USE','USING','UTC_DATE','UTC_TIME','UTC_TIMESTAMP',
  'VALUES','VARBINARY','VARCHAR','VARCHARACTER','VARYING','VIRTUAL','WHEN','WHERE','WHILE',
  'WITH','WRITE','XOR','YEAR_MONTH','ZEROFILL']);

function quoteIdent(name) {
  return MYSQL_RESERVED.has(name.toUpperCase()) ? `\`${name}\`` : name;
}

function getColumnDef(col) {
  let typeDef = col.type;
  if (['VARCHAR','CHAR'].includes(col.type)) {
    typeDef += `(${col.length || 255})`;
  } else if (col.extra) {
    typeDef += col.extra;
  }

  let def = `  \`${col.name}\` ${typeDef}`;
  if (col.autoIncrement) def += ' AUTO_INCREMENT';
  if (!col.nullable) def += ' NOT NULL';
  else def += ' DEFAULT NULL';
  return def;
}

function escapeSQL(val) {
  if (val === '' || val === null || val === undefined) return 'NULL';
  const s = String(val);
  if (/^(true|yes|si|sí)$/i.test(s)) return '1';
  if (/^(false|no)$/i.test(s)) return '0';
  if (/^-?\d+(\.\d+)?$/.test(s)) return s;
  if (/^\d{4}-\d{2}-\d{2}/.test(s)) return `'${s}'`;
  return `'${s.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
}

function generateCreateTable(tableName) {
  const colDefs = state.columns.map(getColumnDef);
  const pks = state.columns.filter(c => c.primaryKey).map(c => `\`${c.name}\``);
  if (pks.length) colDefs.push(`  PRIMARY KEY (${pks.join(', ')})`);

  const engine  = engineSel.value;
  const charset = charsetSel.value;

  return `CREATE TABLE IF NOT EXISTS \`${tableName}\` (\n${colDefs.join(',\n')}\n) ENGINE=${engine} DEFAULT CHARSET=${charset};`;
}

function generateInserts(tableName) {
  if (!state.rows.length) return '-- No hay datos para insertar';
  const cols = state.columns.map(c => `\`${c.name}\``).join(', ');
  const header = `INSERT INTO \`${tableName}\` (${cols}) VALUES`;

  // Batch inserts (250 rows per statement)
  const batches = [];
  const batchSize = 250;
  for (let i = 0; i < state.rows.length; i += batchSize) {
    const chunk = state.rows.slice(i, i + batchSize);
    const vals = chunk.map(row => {
      const cells = state.columns.map((col, ci) => escapeSQL(row[ci] ?? ''));
      return `  (${cells.join(', ')})`;
    });
    batches.push(`${header}\n${vals.join(',\n')};`);
  }
  return batches.join('\n\n');
}

function generateFullSQL(tableName) {
  const ts = new Date().toISOString().replace('T',' ').slice(0,19);
  const divider = '-- ' + '─'.repeat(60);
  return [
    `-- ${divider.slice(3)}`,
    `-- Generado por CSVSQL`,
    `-- Fecha: ${ts}`,
    `-- Tabla: ${tableName}`,
    `-- Filas: ${state.rows.length}`,
    `-- ${divider.slice(3)}`,
    '',
    `SET NAMES utf8mb4;`,
    `SET FOREIGN_KEY_CHECKS = 0;`,
    '',
    divider,
    `-- ESTRUCTURA DE LA TABLA`,
    divider,
    '',
    generateCreateTable(tableName),
    '',
    divider,
    `-- DATOS DE LA TABLA`,
    divider,
    '',
    generateInserts(tableName),
    '',
    `SET FOREIGN_KEY_CHECKS = 1;`,
  ].join('\n');
}

// ── Syntax Highlighting ─────────────────────────────────────
function highlightSQL(sql) {
  const keywords = ['SELECT','INSERT','INTO','VALUES','CREATE','TABLE','IF','NOT','EXISTS',
    'PRIMARY','KEY','AUTO_INCREMENT','DEFAULT','NULL','ENGINE','CHARSET','SET','FOREIGN',
    'CHECK','CONSTRAINT','INDEX','UNIQUE','ALTER','ADD','DROP','COLUMN','MODIFY','REFERENCES',
    'ON','UPDATE','DELETE','CASCADE','RESTRICT','INT','BIGINT','TINYINT','SMALLINT','MEDIUMINT',
    'VARCHAR','CHAR','TEXT','MEDIUMTEXT','LONGTEXT','DATE','DATETIME','TIMESTAMP','TIME',
    'DECIMAL','FLOAT','DOUBLE','BOOLEAN','JSON','BLOB'];

  return sql
    .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
    .replace(/(--[^\n]*)/g, '<span class="cmt">$1</span>')
    .replace(/`([^`]+)`/g, '<span class="col">`$1`</span>')
    .replace(/'([^']*)'/g, "<span class=\"str\">'$1'</span>")
    .replace(/\b(\d+(?:\.\d+)?)\b/g, '<span class="num">$1</span>')
    .replace(new RegExp(`\\b(${keywords.join('|')})\\b`, 'gi'),
      m => `<span class="kw">${m.toUpperCase()}</span>`);
}

// ── AI Enhancement via Anthropic API ──────────────────────
async function aiDetectAndEnhance() {
  const tableName = sanitizeIdent(tableNameInput.value) || 'mi_tabla';
  const preview = state.rows.slice(0, 5).map(r => r.join(' | ')).join('\n');
  const headerLine = state.headers.join(', ');

  const prompt = `Eres un experto en bases de datos MySQL. Analiza estos datos CSV y devuelve SOLO un JSON válido (sin markdown, sin backticks, sin explicaciones) con:
- "tableName": nombre sugerido en snake_case para la tabla MySQL (usa "${tableName}" como base)
- "columns": array de objetos con { "originalIndex": número, "mysqlName": nombre en snake_case, "type": tipo MySQL óptimo, "length": número o null, "nullable": boolean, "primaryKey": boolean, "autoIncrement": boolean, "comment": descripción breve }

Encabezados: ${headerLine}
Primeras filas de datos:
${preview}

Responde SOLO con el JSON, nada más.`;

  try {
    const res = await fetch('https://api.anthropic.com/v1/messages', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        model: 'claude-sonnet-4-20250514',
        max_tokens: 1000,
        messages: [{ role: 'user', content: prompt }]
      })
    });
    if (!res.ok) throw new Error(`API error ${res.status}`);
    const data = await res.json();
    const text = data.content?.map(b => b.text || '').join('') || '';
    const clean = text.replace(/```json|```/g, '').trim();
    const parsed = JSON.parse(clean);

    if (parsed.tableName) {
      tableNameInput.value = parsed.tableName;
    }
    if (parsed.columns && Array.isArray(parsed.columns)) {
      parsed.columns.forEach(ai => {
        const col = state.columns[ai.originalIndex];
        if (!col) return;
        if (ai.mysqlName) col.name = ai.mysqlName;
        if (ai.type)      col.type = ai.type;
        if (ai.length != null) col.length = ai.length;
        col.nullable      = ai.nullable      ?? col.nullable;
        col.primaryKey    = ai.primaryKey    ?? col.primaryKey;
        col.autoIncrement = ai.autoIncrement ?? col.autoIncrement;
        col.comment       = ai.comment       || '';
      });
    }
    return true;
  } catch (e) {
    console.warn('AI enhancement failed:', e.message);
    return false;
  }
}

// ── Render SQL ─────────────────────────────────────────────
function renderSQL() {
  const tableName = sanitizeIdent(tableNameInput.value) || 'mi_tabla';
  let sql = '';
  if (state.currentTab === 'create') {
    sql = generateCreateTable(tableName);
  } else if (state.currentTab === 'insert') {
    sql = generateInserts(tableName);
  } else {
    sql = generateFullSQL(tableName);
  }
  sqlCode.innerHTML = highlightSQL(sql);
  return sql;
}

// ── Show / Hide sections ───────────────────────────────────
function show(el) { el.classList.remove('hidden'); }
function hide(el) { el.classList.add('hidden'); }

// ── Toast ──────────────────────────────────────────────────
function showToast(msg, type = 'success') {
  const toast = $('toast');
  const icons = { success: '✓', error: '✕', info: 'ℹ' };
  toast.textContent = '';
  toast.className = `toast ${type}`;
  toast.textContent = `${icons[type]} ${msg}`;
  toast.classList.add('show');
  setTimeout(() => toast.classList.remove('show'), 3000);
}

// ── Helpers ────────────────────────────────────────────────
function escapeHtml(s) {
  return String(s ?? '')
    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
    .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── Main parse flow ────────────────────────────────────────
async function parseAndRender() {
  const raw = csvInput.value.trim();
  if (!raw) { showToast('Pega datos CSV primero', 'error'); return; }

  try {
    const { headers, rows } = parseCSV(raw);
    state.headers = headers;
    state.rows    = rows;
    state.columns = headers.map((h, i) => ({
      name: sanitizeIdent(h),
      type: null, length: null, extra: '',
      nullable: true, primaryKey: false, autoIncrement: false, comment: ''
    }));

    // Detect types locally
    state.columns.forEach((col, i) => {
      const det = detectType(state.rows.map(r => r[i]));
      col.type  = det.type;
      col.length = det.length || null;
      col.extra  = det.extra  || '';
    });

    buildColumnCards();
    renderTable();

    show(sectionConfig);
    show(sectionPreview);
    show(generateBar);
    hide(sectionSQL);

    showToast(`${rows.length} filas · ${headers.length} columnas procesadas`);
  } catch(e) {
    showToast(e.message, 'error');
  }
}

// ── Generate SQL ───────────────────────────────────────────
async function generateSQL() {
  const btn = btnGenerateSQL;
  btn.disabled = true;
  btn.innerHTML = `<span style="animation:spin 1s linear infinite;display:inline-block">⟳</span> Analizando con IA...`;

  // Try AI enhancement
  const aiOk = await aiDetectAndEnhance();

  // Rebuild UI with AI-enhanced columns
  buildColumnCards();

  // Render SQL
  state.currentTab = 'full';
  document.querySelectorAll('.sql-tab').forEach(t => t.classList.remove('active'));
  document.querySelector('[data-tab="full"]').classList.add('active');
  renderSQL();

  show(sectionSQL);
  sectionSQL.scrollIntoView({ behavior: 'smooth', block: 'start' });

  btn.disabled = false;
  btn.innerHTML = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg> Regenerar SQL`;

  showToast(aiOk ? '✨ SQL generado con análisis IA' : 'SQL generado (sin IA)', aiOk ? 'success' : 'info');
}

// ── Copy SQL ───────────────────────────────────────────────
function copySQL() {
  const text = sqlCode.textContent;
  navigator.clipboard.writeText(text).then(() => {
    showToast('SQL copiado al portapapeles');
  }).catch(() => {
    const ta = document.createElement('textarea');
    ta.value = text;
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
    showToast('SQL copiado');
  });
}

// ── Download SQL ───────────────────────────────────────────
function downloadSQL() {
  const tableName = sanitizeIdent(tableNameInput.value) || 'mi_tabla';
  const text = sqlCode.textContent;
  const blob = new Blob([text], { type: 'text/sql;charset=utf-8' });
  const url  = URL.createObjectURL(blob);
  const a    = document.createElement('a');
  a.href = url; a.download = `${tableName}.sql`;
  a.click();
  URL.revokeObjectURL(url);
  showToast(`Descargando ${tableName}.sql`);
}

// ── CSS spin keyframe ──────────────────────────────────────
const style = document.createElement('style');
style.textContent = '@keyframes spin { to { transform: rotate(360deg); } }';
document.head.appendChild(style);

// ── Events ─────────────────────────────────────────────────
btnParse.addEventListener('click', parseAndRender);
btnSample.addEventListener('click', () => {
  csvInput.value = SAMPLE;
  showToast('Datos de ejemplo cargados', 'info');
});
btnGenerateSQL.addEventListener('click', generateSQL);
btnCopySQL.addEventListener('click', copySQL);
btnDownloadSQL.addEventListener('click', downloadSQL);

document.querySelectorAll('.sql-tab').forEach(tab => {
  tab.addEventListener('click', () => {
    document.querySelectorAll('.sql-tab').forEach(t => t.classList.remove('active'));
    tab.classList.add('active');
    state.currentTab = tab.dataset.tab;
    renderSQL();
  });
});

// Re-render SQL when table name changes
tableNameInput.addEventListener('input', () => {
  if (!sectionSQL.classList.contains('hidden')) renderSQL();
});

// Keyboard: Ctrl+Enter to parse
csvInput.addEventListener('keydown', e => {
  if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') parseAndRender();
});
