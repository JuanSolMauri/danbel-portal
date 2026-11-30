"""Exporta las facturas de venta de los últimos años para el portal de clientes.

Lee tfactures.DBF (cabeceras) y tlinfac.DBF (líneas) de cada empresa y escribe dos ficheros
pequeños comprimidos, FACTURAS_WEB.csv.gz y LINFAC_WEB.csv.gz, que sync_web.ps1 sube al portal.
Solo lee las DBF del ERP: no escribe nada en las carpetas DADES.

Uso:  python export_facturas.py <carpeta_salida>
El gzip es determinista (sin fecha ni nombre): si las facturas no cambian, el fichero es idéntico byte a
byte y sync_web.ps1 no lo vuelve a subir. Sale con código distinto de 0 si algo falla.
"""
import csv
import datetime as dt
import gzip
import os
import re
import struct
import sys

BASE = os.environ.get("DANBEL_BASE", r"E:\Mi unidad\Danbel Group")
# Empresa -> (nombre en el portal, ¿usa los códigos de cliente de Danbel?)
EMPRESAS = {
    "Danbel": ("Danbel", True),
    "Calden": ("Calden", True),
    "Premium": ("Premium", True),
    "Niche": ("Niche", True),
    "Farma": ("Farma", False),   # numeración propia: se relaciona con Danbel por NIF
    "Olevi": ("Olevi", False),   # numeración propia: se relaciona con Danbel por NIF
}
ANYS = 3                 # año actual y los dos anteriores
# Solo se publican estas series (E y G nunca, por indicación de Joan 30/11/2026).
SERIES_VISIBLES = {"A", "B", "R"}

HEAD_FIELDS = ["SERIE", "EXERCICI", "FACTURA", "DATAFAC", "CLIENT", "RAZON", "BASEIMPON", "IVA",
               "CUOTAIVA", "REC", "IMPREC", "FORMAPAGO"]
LINE_FIELDS = ["SERIE", "EXERCICI", "FACTURA", "LINIAFAC", "MATERIAL", "DESCRIPCIO", "CANTITAT",
               "PREUUNI", "DTO", "DTO2", "DTO3", "TOTALLIN"]


def read_dbf(path, wanted, keep=None):
    """Lee solo los campos pedidos de una DBF (dBase/VFP), sin las filas borradas.

    keep(rec) decide qué filas se devuelven; se evalúa sobre los campos ya decodificados.
    """
    with open(path, "rb") as fh:
        data = fh.read()
    nrec, hlen, rlen = struct.unpack("<IHH", data[4:12])
    fields, off, pos = {}, 1, 32
    while pos < hlen and data[pos] != 0x0D:
        d = data[pos:pos + 32]
        name = d[:11].split(b"\0")[0].decode("ascii", "replace").strip().upper()
        ftype, flen, fdec = chr(d[11]), d[16], d[17]
        fields[name] = (ftype, off, flen, fdec)
        off += flen
        pos += 32
    missing = [w for w in wanted if w not in fields]
    if missing:
        raise RuntimeError(f"{os.path.basename(path)}: faltan campos {missing}")
    spec = [(w,) + fields[w] for w in wanted]
    out = []
    for i in range(nrec):
        start = hlen + i * rlen
        rec = data[start:start + rlen]
        if len(rec) < rlen or rec[0:1] == b"*":
            continue
        row = {}
        for name, ftype, o, ln, dec in spec:
            raw = rec[o:o + ln]
            if ftype in "CV":
                row[name] = raw.decode("cp1252", "replace").rstrip(" \0")
            elif ftype in "NF":
                s = raw.strip(b" \0")
                try:
                    row[name] = float(s) if s and s not in (b".", b"-") else 0.0
                except ValueError:
                    row[name] = 0.0
            elif ftype == "D":
                s = raw.decode("ascii", "replace").strip()
                row[name] = dt.date(int(s[:4]), int(s[4:6]), int(s[6:8])) if len(s) == 8 and s.isdigit() and s != "00000000" else None
            elif ftype == "I":
                row[name] = float(struct.unpack("<i", raw)[0])
            elif ftype == "Y":
                row[name] = struct.unpack("<q", raw)[0] / 10000.0
            elif ftype == "B":
                row[name] = struct.unpack("<d", raw)[0]
            elif ftype == "L":
                row[name] = raw in (b"T", b"t", b"Y", b"y")
            else:
                row[name] = None
        if keep is None or keep(row):
            out.append(row)
    return out


def norm_nif(nif):
    nif = re.sub(r"[^0-9A-Z]", "", (nif or "").upper())
    return nif[2:] if nif.startswith("ES") and len(nif) > 9 else nif


def nif_map(dades):
    """Código de cliente -> NIF normalizado, de TCLIENT.DBF."""
    path = find(dades, "TCLIENT.DBF")
    if not path:
        return {}
    rows = read_dbf(path, ["CODI", "NIF"])
    return {int(r["CODI"]): norm_nif(r["NIF"]) for r in rows if r["CODI"]}


def payment_names(dades):
    """Código de forma de pago -> descripción, de TFORMAPAGO.DBF (si existe)."""
    path = find(dades, "TFORMAPAGO.DBF")
    if not path:
        return {}
    return {r["CODI"].strip(): r["DESCRIPCIO"].strip() for r in read_dbf(path, ["CODI", "DESCRIPCIO"]) if r["CODI"].strip()}


def find(folder, name):
    try:
        for entry in os.listdir(folder):
            if entry.upper() == name:
                return os.path.join(folder, entry)
    except FileNotFoundError:
        pass
    return None


def fmt(v, dec=2):
    return f"{v:.{dec}f}"


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    outdir = sys.argv[1]
    os.makedirs(outdir, exist_ok=True)
    for folder in EMPRESAS:
        dades = os.path.join(BASE, folder, "DADES")
        for t in ("TFACTURES.DBF", "TLINFAC.DBF"):
            if not find(dades, t):
                raise RuntimeError(f"No se encuentra {t} en {dades}")

    first_year = dt.date.today().year - ANYS + 1
    today = dt.date.today()
    # NIF -> código Danbel, para las empresas con numeración propia.
    danbel_nifs = {}
    for code, nif in nif_map(os.path.join(BASE, "Danbel", "DADES")).items():
        if nif and nif not in danbel_nifs:
            danbel_nifs[nif] = code

    heads_out, lines_out = [], []
    for folder, (label, shared_codes) in EMPRESAS.items():
        dades = os.path.join(BASE, folder, "DADES")
        own_nifs = {} if shared_codes else nif_map(dades)
        payments = payment_names(dades)
        keep = lambda r: (r["EXERCICI"] >= first_year and r["SERIE"].strip().upper() in SERIES_VISIBLES)
        heads = read_dbf(find(dades, "TFACTURES.DBF"), HEAD_FIELDS, keep)
        keys = {}
        for h in heads:
            if not h["DATAFAC"] or h["DATAFAC"] > today + dt.timedelta(days=31):
                continue  # sin fecha o con fecha imposible (errores de tecleo)
            client = int(h["CLIENT"] or 0)
            if not shared_codes:
                client = danbel_nifs.get(own_nifs.get(client, ""), 0)
            if client <= 0:
                continue
            key = (h["SERIE"].strip(), int(h["EXERCICI"]), int(h["FACTURA"]))
            total = round(h["BASEIMPON"] + h["CUOTAIVA"] + h["IMPREC"], 2)
            keys[key] = True
            heads_out.append([label, key[0], key[1], key[2], h["DATAFAC"].isoformat(), client, h["RAZON"].strip(),
                              fmt(h["BASEIMPON"]), fmt(h["IVA"], 1), fmt(h["CUOTAIVA"]), fmt(h["REC"], 1),
                              fmt(h["IMPREC"]), fmt(total),
                              payments.get(h["FORMAPAGO"].strip(), h["FORMAPAGO"].strip())])
        lines = read_dbf(find(dades, "TLINFAC.DBF"), LINE_FIELDS, keep)
        for ln in lines:
            key = (ln["SERIE"].strip(), int(ln["EXERCICI"]), int(ln["FACTURA"]))
            if key not in keys:
                continue
            lines_out.append([label, key[0], key[1], key[2], int(ln["LINIAFAC"]), ln["MATERIAL"].strip(),
                              ln["DESCRIPCIO"].strip(), fmt(ln["CANTITAT"]), fmt(ln["PREUUNI"], 3),
                              fmt(ln["DTO"]), fmt(ln["DTO2"]), fmt(ln["DTO3"]), fmt(ln["TOTALLIN"], 3)])
        print(f"{label}: {len(keys)} facturas")

    write_gz(os.path.join(outdir, "FACTURAS_WEB.csv.gz"),
             ["empresa", "serie", "ejercicio", "numero", "fecha", "cliente", "razon", "base", "iva_pct", "iva",
              "rec_pct", "rec", "total", "forma_pago"], heads_out)
    write_gz(os.path.join(outdir, "LINFAC_WEB.csv.gz"),
             ["empresa", "serie", "ejercicio", "numero", "linea", "articulo", "descripcion", "cantidad", "precio",
              "dto", "dto2", "dto3", "importe"], lines_out)
    print(f"OK {len(heads_out)} facturas, {len(lines_out)} lineas (desde {first_year})")
    return 0


def write_gz(path, header, rows):
    import io
    text = io.StringIO(newline="")
    w = csv.writer(text, delimiter=";", lineterminator="\n")
    w.writerow(header)
    w.writerows(rows)
    tmp = path + ".tmp"
    with open(tmp, "wb") as raw, gzip.GzipFile(filename="", mode="wb", fileobj=raw, mtime=0) as gz:
        gz.write(text.getvalue().encode("utf-8"))
    os.replace(tmp, path)


if __name__ == "__main__":
    sys.exit(main())
