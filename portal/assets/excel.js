// Botón «Descargar Excel»: guarda en un .xlsx las tablas que se ven en la página
// (respeta la búsqueda, las columnas visibles y las unidades escritas). Sin librerías externas.
(function () {
  "use strict";
  var button = document.getElementById("excel-download");
  var main = document.querySelector("main");
  if (!button || !main) return;

  var visibleTables = function () {
    return Array.prototype.filter.call(main.querySelectorAll("table"), function (t) {
      return !t.closest("[hidden]:not(.tab-panel)");
    });
  };
  if (!main.querySelector("table")) return;
  button.hidden = false;

  var clean = function (s) { return (s || "").replace(/\s+/g, " ").trim(); };

  // Convierte el texto de una celda en número cuando es un importe, un porcentaje o una cantidad.
  var toCell = function (text, header) {
    text = clean(text);
    if (text === "" || text === "—" || text === "-") return { v: "" };
    var m;
    if ((m = text.match(/^(-?[\d.]*\d(?:,\d+)?)\s*€$/))) {
      return { v: parseFloat(m[1].replace(/\./g, "").replace(",", ".")), s: 2 };
    }
    if ((m = text.match(/^(-?\d+(?:,\d+)?)\s*%$/))) {
      var n = parseFloat(m[1].replace(",", "."));
      return { v: n / 100, s: n % 1 === 0 ? 3 : 4 };
    }
    var textual = /ean|ref|c[oó]digo|cliente|usuario/i.test(header || "");
    if (!textual && /^-?\d{1,7}$/.test(text) && !/^0\d/.test(text)) return { v: parseInt(text, 10) };
    return { v: text };
  };

  // La columna «EAN / Ref.» lleva dos datos: se separa en dos columnas.
  var isSplit = function (h) { return /^ean\s*\/\s*ref/i.test(h); };

  var collect = function () {
    var rows = [];
    var h1 = main.querySelector("h1");
    var h2 = main.querySelector(".results-head h2");
    var account = document.querySelector(".header .account");
    rows.push([{ v: clean(h1 && h1.textContent) + (h2 ? " · " + clean(h2.textContent) : ""), s: 1 }]);
    var sub = [];
    if (account) sub.push(clean(account.textContent));
    var count = main.querySelector(".result-count");
    if (count) sub.push(clean(count.textContent));
    var q = document.getElementById("product-search");
    if (q && q.value.trim()) sub.push("Búsqueda: «" + q.value.trim() + "»");
    sub.push("Descargado el " + new Date().toLocaleString("es-ES"));
    rows.push([{ v: sub.join(" · ") }]);

    var lastHeader = null;
    visibleTables().forEach(function (table) {
      var ths = Array.prototype.map.call(table.querySelectorAll("thead th"), function (th) { return clean(th.textContent); });
      var keep = ths.map(function (h) { return h !== ""; });
      var header = [];
      ths.forEach(function (h, i) {
        if (!keep[i]) return;
        if (isSplit(h)) header.push({ v: "EAN", s: 5 }, { v: "Referencia", s: 5 });
        else header.push({ v: h, s: 5 });
      });
      var section = table.closest(".sergio-section");
      var heading = section && section.querySelector(".sergio-section-heading h3");
      rows.push([]);
      if (heading) rows.push([{ v: clean(heading.textContent), s: 1 }]);
      var headerKey = JSON.stringify(header);
      if (heading || headerKey !== lastHeader) rows.push(header);
      lastHeader = headerKey;

      Array.prototype.forEach.call(table.querySelectorAll("tbody tr"), function (tr) {
        if (tr.hidden) return;
        var row = [];
        Array.prototype.forEach.call(tr.children, function (td, i) {
          if (i < ths.length && !keep[i]) return;
          var h = ths[i] || "";
          var input = td.querySelector("input, select, textarea");
          if (isSplit(h)) {
            var small = td.querySelector("small");
            var code = small ? clean(small.textContent) : "";
            var ean = clean(td.textContent);
            if (code && ean.slice(-code.length) === code) ean = ean.slice(0, -code.length);
            row.push(toCell(ean, "EAN"), toCell(code, "Ref"));
          } else if (input) {
            row.push(toCell(input.value, h));
          } else {
            row.push(toCell(td.textContent, h));
          }
        });
        rows.push(row);
      });
    });

    // Resumen del pedido (página de catálogo).
    var breakdown = main.querySelectorAll(".order-breakdown > div");
    var total = main.querySelector(".order-total");
    if (breakdown.length || total) {
      rows.push([]);
      rows.push([{ v: "Resumen del pedido", s: 1 }]);
      Array.prototype.forEach.call(breakdown, function (d) {
        rows.push([{ v: clean(d.querySelector("dt").textContent) }, toCell(d.querySelector("dd").textContent)]);
      });
      if (total) rows.push([{ v: "Total", s: 1 }, toCell(clean(total.textContent).replace(/^Total\s*/i, ""))]);
      var notes = document.getElementById("order-notes");
      if (notes && notes.value.trim()) rows.push([{ v: "Observaciones" }, { v: notes.value.trim() }]);
    }
    return rows;
  };

  // ---------- Generador XLSX mínimo ----------
  var esc = function (s) {
    return String(s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; })
      .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, "");
  };
  var colName = function (i) { var s = ""; i++; while (i > 0) { var r = (i - 1) % 26; s = String.fromCharCode(65 + r) + s; i = Math.floor((i - 1) / 26); } return s; };

  var sheetXml = function (rows) {
    var widths = [];
    var body = rows.map(function (row, r) {
      var cells = row.map(function (c, i) {
        if (c.v === "" || c.v === undefined) return "";
        var ref = colName(i) + (r + 1);
        var style = c.s ? ' s="' + c.s + '"' : "";
        var len = typeof c.v === "number" ? 12 : String(c.v).length;
        if (!(r < 2 && i === 0)) widths[i] = Math.max(widths[i] || 8, Math.min(len + 2, 60));
        if (typeof c.v === "number") return '<c r="' + ref + '"' + style + "><v>" + c.v + "</v></c>";
        return '<c r="' + ref + '"' + style + ' t="inlineStr"><is><t xml:space="preserve">' + esc(c.v) + "</t></is></c>";
      }).join("");
      return '<row r="' + (r + 1) + '">' + cells + "</row>";
    }).join("");
    var cols = widths.map(function (w, i) { return '<col min="' + (i + 1) + '" max="' + (i + 1) + '" width="' + (w || 8) + '" customWidth="1"/>'; }).join("");
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
      (cols ? "<cols>" + cols + "</cols>" : "") + "<sheetData>" + body + "</sheetData></worksheet>";
  };

  var files = function (rows, sheetName) {
    return {
      "[Content_Types].xml": '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      "_rels/.rels": '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      "xl/workbook.xml": '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' + esc(sheetName) + '" sheetId="1" r:id="rId1"/></sheets></workbook>',
      "xl/_rels/workbook.xml.rels": '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
      // Estilos: 0 normal, 1 negrita, 2 euros, 3 porcentaje entero, 4 porcentaje con decimales, 5 cabecera.
      "xl/styles.xml": '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00\\ &quot;€&quot;"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EDF1"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="9" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
      "xl/worksheets/sheet1.xml": sheetXml(rows)
    };
  };

  var crcTable = (function () {
    var t = [];
    for (var n = 0; n < 256; n++) { var c = n; for (var k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; }
    return t;
  })();
  var crc32 = function (bytes) { var c = 0xFFFFFFFF; for (var i = 0; i < bytes.length; i++) c = crcTable[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; };

  // ZIP sin compresión (método «stored»): suficiente para un .xlsx.
  var zip = function (entries) {
    var enc = new TextEncoder();
    var parts = [], central = [], offset = 0;
    var u16 = function (v) { return [v & 0xFF, (v >>> 8) & 0xFF]; };
    var u32 = function (v) { return [v & 0xFF, (v >>> 8) & 0xFF, (v >>> 16) & 0xFF, (v >>> 24) & 0xFF]; };
    Object.keys(entries).forEach(function (name) {
      var nameBytes = enc.encode(name), data = enc.encode(entries[name]), crc = crc32(data);
      var common = [].concat(u16(20), u16(0x0800), u16(0), u16(0), u16(0x21), u32(crc), u32(data.length), u32(data.length), u16(nameBytes.length), u16(0));
      var local = new Uint8Array([].concat(u32(0x04034b50), common));
      parts.push(local, nameBytes, data);
      central.push(new Uint8Array([].concat(u32(0x02014b50), u16(20), common, u16(0), u16(0), u16(0), u32(0), u32(offset))), nameBytes);
      offset += local.length + nameBytes.length + data.length;
    });
    var size = central.reduce(function (s, p) { return s + p.length; }, 0);
    var count = Object.keys(entries).length;
    var end = new Uint8Array([].concat(u32(0x06054b50), u16(0), u16(0), u16(count), u16(count), u32(size), u32(offset), u16(0)));
    return new Blob(parts.concat(central, [end]), { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
  };

  var slug = function (s) {
    return clean(s).normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^A-Za-z0-9]+/g, "_").replace(/^_+|_+$/g, "").slice(0, 60);
  };

  button.addEventListener("click", function () {
    var rows = collect();
    var h1 = main.querySelector("h1"), h2 = main.querySelector(".results-head h2");
    var title = h2 ? h2.textContent : (h1 ? h1.textContent : "Portal");
    var d = new Date(), pad = function (n) { return (n < 10 ? "0" : "") + n; };
    var name = "Danbel_" + (slug(title) || "Portal") + "_" + d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + ".xlsx";
    var sheetName = (clean(title).replace(/[\\\/?*\[\]:]/g, " ").slice(0, 31)) || "Hoja1";
    var blob = zip(files(rows, sheetName));
    var a = document.createElement("a");
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
  });
})();
