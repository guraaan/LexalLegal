/* ==========================================================================
   Intérprete de dictado para pagarés (español de México)
   Convierte lo que el usuario dice (o escribe) en datos del pagaré:
   monto, número de pagarés, lugar, fecha de suscripción, vencimientos e interés.
   No toca la página: es solo lógica, así se puede probar con Node (ver /pruebas).
   ========================================================================== */
(function (raiz, fabrica) {
  if (typeof module === "object" && module.exports) module.exports = fabrica();
  else raiz.VozParser = fabrica();
})(typeof self !== "undefined" ? self : this, function () {
  "use strict";

  /* ---------- Utilidades de texto ---------- */

  /* Minúsculas y sin acentos, conservando la longitud (así los índices sirven en el texto original) */
  function norm(texto) {
    let salida = "";
    for (const ch of String(texto)) {
      const base = ch.normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();
      salida += base.length === ch.length ? base : ch.toLowerCase();
    }
    return salida;
  }

  const MESES_RE = "enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre";
  const NOMBRES_MES = ["", "enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto",
    "septiembre", "octubre", "noviembre", "diciembre"];
  const MES = new Map(NOMBRES_MES.slice(1).map((m, i) => [m, i + 1]));
  MES.set("setiembre", 9);

  const UNI = new Map(Object.entries({
    un: 1, uno: 1, una: 1, dos: 2, tres: 3, cuatro: 4, cinco: 5, seis: 6, siete: 7, ocho: 8, nueve: 9,
    diez: 10, once: 11, doce: 12, trece: 13, catorce: 14, quince: 15, dieciseis: 16, diecisiete: 17,
    dieciocho: 18, diecinueve: 19, veinte: 20, veintiun: 21, veintiuno: 21, veintiuna: 21, veintidos: 22,
    veintitres: 23, veinticuatro: 24, veinticinco: 25, veintiseis: 26, veintisiete: 27, veintiocho: 28,
    veintinueve: 29
  }));
  const DEC = new Map(Object.entries({
    treinta: 30, cuarenta: 40, cincuenta: 50, sesenta: 60, setenta: 70, ochenta: 80, noventa: 90
  }));
  const CEN = new Map(Object.entries({
    cien: 100, ciento: 100, doscientos: 200, doscientas: 200, trescientos: 300, trescientas: 300,
    cuatrocientos: 400, cuatrocientas: 400, quinientos: 500, quinientas: 500, seiscientos: 600,
    seiscientas: 600, setecientos: 700, setecientas: 700, ochocientos: 800, ochocientas: 800,
    novecientos: 900, novecientas: 900
  }));
  const ORDINALES = new Map(Object.entries({
    primer: 1, primero: 1, primera: 1, segundo: 2, segunda: 2, tercer: 3, tercero: 3, tercera: 3,
    cuarto: 4, cuarta: 4, quinto: 5, quinta: 5, sexto: 6, sexta: 6, septimo: 7, septima: 7,
    octavo: 8, octava: 8, noveno: 9, novena: 9, decimo: 10, decima: 10
  }));

  const esDigitos = t => /^\d/.test(t);
  const esNum = t => esDigitos(t) || UNI.has(t) || DEC.has(t) || CEN.has(t) ||
    t === "mil" || t === "millon" || t === "millones";

  function tokenizar(n) {
    const re = /\d+(?:[.,]\d+)*|[a-z]+/g;
    const salida = [];
    let m;
    while ((m = re.exec(n))) salida.push({ t: m[0], i: m.index, f: m.index + m[0].length });
    return unirMiles(n, salida);
  }

  /* El reconocimiento de voz suele escribir "50 000" (espacio entre miles) y "medio millón".
     Se unen en un solo token numérico: "50000" y "500000". */
  function unirMiles(n, tokens) {
    const salida = [];
    for (let k = 0; k < tokens.length; k++) {
      const a = tokens[k], b = tokens[k + 1];
      if (/^\d{1,3}$/.test(a.t) && b && /^\d{3}$/.test(b.t) && /^[ \u00a0\u202f]$/.test(n.slice(a.f, b.i))) {
        let fin = b, j = k + 1, texto = a.t + b.t;
        while (tokens[j + 1] && /^\d{3}$/.test(tokens[j + 1].t) && /^[ \u00a0\u202f]$/.test(n.slice(fin.f, tokens[j + 1].i))) {
          j++; fin = tokens[j]; texto += fin.t;
        }
        salida.push({ t: texto, i: a.i, f: fin.f });
        k = j;
      } else if (a.t === "medio" && b && (b.t === "millon" || b.t === "millones")) {
        salida.push({ t: "500000", i: a.i, f: b.f });
        k++;
      } else salida.push(a);
    }
    return salida;
  }

  /* "50,000" "1,500.50" "50.000,25" "3.5" "3,5" */
  function valorDigitos(t) {
    if (/^\d{1,3}(,\d{3})+(\.\d+)?$/.test(t)) return parseFloat(t.replace(/,/g, ""));
    if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return parseFloat(t.replace(/\./g, "").replace(",", "."));
    if (/^\d+,\d{1,2}$/.test(t)) return parseFloat(t.replace(",", "."));
    return parseFloat(t.replace(/,/g, ""));
  }

  /* "dos millones quinientos mil" → 2500000 ; "50 mil" → 50000 */
  function valorTokens(tokens) {
    let total = 0, actual = 0;
    for (const { t } of tokens) {
      if (esDigitos(t)) actual += valorDigitos(t);
      else if (UNI.has(t)) actual += UNI.get(t);
      else if (DEC.has(t)) actual += DEC.get(t);
      else if (CEN.has(t)) actual += CEN.get(t);
      else if (t === "mil") { total += (actual || 1) * 1000; actual = 0; }
      else if (t === "millon" || t === "millones") { total += (actual || 1) * 1000000; actual = 0; }
    }
    return total + actual;
  }

  /* Un "grupo" es una racha de palabras/cifras que forman un solo número */
  function extenderGrupo(tokens, k) {
    let j = k;
    for (;;) {
      const sig = tokens[j + 1], sig2 = tokens[j + 2];
      if (sig && esNum(sig.t) && !(esDigitos(tokens[j].t) && esDigitos(sig.t))) { j++; continue; }
      if (sig && sig.t === "y" && sig2 && DEC.has(tokens[j].t) && UNI.has(sig2.t) && UNI.get(sig2.t) < 10) { j += 2; continue; }
      return j;
    }
  }

  function agruparNumeros(tokens) {
    const grupos = [];
    let k = 0;
    while (k < tokens.length) {
      if (!esNum(tokens[k].t)) { k++; continue; }
      let b = extenderGrupo(tokens, k);
      let valor = valorTokens(tokens.slice(k, b + 1));
      let f = tokens[b].f;
      // "tres punto cinco" → 3.5
      if (tokens[b + 1] && tokens[b + 1].t === "punto" && tokens[b + 2] && esNum(tokens[b + 2].t)) {
        const bd = extenderGrupo(tokens, b + 2);
        valor = parseFloat(valor + "." + valorTokens(tokens.slice(b + 2, bd + 1)));
        b = bd; f = tokens[bd].f;
      }
      // "tres y medio" → 3.5
      if (tokens[b + 1] && tokens[b + 1].t === "y" && tokens[b + 2] && tokens[b + 2].t === "medio") {
        const ultimo = tokens[b].t;   // "un millón y medio" = 1,500,000 ; "tres mil y medio" = 3,500 ; "tres y medio" = 3.5
        valor += (ultimo === "millon" || ultimo === "millones") ? 500000 : (ultimo === "mil" ? 500 : 0.5);
        b += 2; f = tokens[b].f;
      }
      grupos.push({ a: k, b, i: tokens[k].i, f, valor });
      k = b + 1;
    }
    return grupos;
  }

  /* ---------- Fechas ---------- */

  function fechasNumericas(n) {
    const salida = [];
    const re = /(?<!\d)(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})(?!\d)/g;
    let m;
    while ((m = re.exec(n))) {
      let anio = parseInt(m[3], 10);
      if (m[3].length === 2) anio += 2000;
      salida.push({ dia: +m[1], mes: +m[2], anio, i: m.index, f: m.index + m[0].length });
    }
    return salida;
  }

  /* "quince de diciembre", "primero de enero de dos mil veintisiete", "15 de diciembre de 2026" */
  function fechasPalabras(tokens, grupos) {
    const salida = [];
    tokens.forEach((tk, m) => {
      if (!MES.has(tk.t) || !tokens[m - 1] || tokens[m - 1].t !== "de") return;
      const fin = m - 2;
      const dt = tokens[fin];
      if (!dt) return;
      let dia = null, ini = fin;
      if (esDigitos(dt.t)) dia = parseInt(dt.t, 10);
      else if (dt.t === "primero" || dt.t === "primer") dia = 1;
      else if (tokens[fin - 2] && DEC.has(tokens[fin - 2].t) && tokens[fin - 1].t === "y" &&
               UNI.has(dt.t) && UNI.get(dt.t) < 10) {
        dia = DEC.get(tokens[fin - 2].t) + UNI.get(dt.t); ini = fin - 2;
      } else if (UNI.has(dt.t) && UNI.get(dt.t) <= 31) dia = UNI.get(dt.t);
      else if (dt.t === "treinta") dia = 30;
      if (!dia || dia < 1 || dia > 31) return;

      let p = m + 1, b = m, anio = null;
      if (tokens[p] && (tokens[p].t === "de" || tokens[p].t === "del")) p++;
      const g = grupos.find(x => x.a === p);
      if (g && g.valor >= 1900 && g.valor <= 2100) { anio = Math.round(g.valor); b = g.b; }
      salida.push({ dia, mes: MES.get(tk.t), anio, a: ini, b, i: tokens[ini].i, f: tokens[b].f });
    });
    return salida;
  }

  function ultimoIndice(texto, regex) {
    let ultimo = -1, m;
    const re = new RegExp(regex.source, "g");
    while ((m = re.exec(texto))) { ultimo = m.index; if (m[0] === "") re.lastIndex++; }
    return ultimo;
  }

  /* ¿Es la fecha de suscripción (cuándo se firma) o de vencimiento (cuándo se paga)? */
  function rolDeFecha(n, d) {
    const antes = n.slice(Math.max(0, d.i - 45), d.i);
    const iv = ultimoIndice(antes, /venc\w*/);
    const is = ultimoIndice(antes, /suscri\w*|firm\w*|expedi\w*|expid\w*|con fecha|fecha de hoy/);
    if (iv < 0 && is < 0) return "venc";
    return is > iv ? "susc" : "venc";
  }

  const dosDigitos = x => String(x).padStart(2, "0");

  /* Convierte {dia, mes, anio?} en 'AAAA-MM-DD'. Si falta el año, elige el que tenga sentido. */
  function resolverFecha(f, tipo, ref) {
    if (!f) return null;
    const hoyIso = ref;
    let anio = f.anio;
    if (anio != null && anio < 100) anio += 2000;
    const aRef = parseInt(hoyIso.slice(0, 4), 10);
    const iso = y => y + "-" + dosDigitos(f.mes) + "-" + dosDigitos(f.dia);
    const real = y => {
      const d = new Date(Date.UTC(y, f.mes - 1, f.dia));
      return d.getUTCFullYear() === y && d.getUTCMonth() === f.mes - 1 && d.getUTCDate() === f.dia;
    };
    if (anio == null) {
      anio = aRef;
      if (tipo === "venc" && iso(anio) < hoyIso) anio++;
    }
    return real(anio) ? iso(anio) : null;
  }

  function fechaLarga(iso) {
    if (!iso) return "";
    const [a, m, d] = iso.split("-").map(Number);
    return d + " de " + NOMBRES_MES[m] + " de " + a;
  }

  /* ---------- Texto auxiliar: lugar, nombre ---------- */

  function tituloEspanol(txt) {
    const chicas = new Set(["de", "del", "la", "las", "los", "y", "el", "en"]);
    return txt.trim().split(/\s+/).map((p, i) => {
      const bajo = p.toLowerCase();
      if (i > 0 && chicas.has(bajo)) return bajo;
      return bajo.charAt(0).toUpperCase() + bajo.slice(1);
    }).join(" ");
  }

  const CORTE = "(?=[,.;]|\\s+(?:vence|vencimiento|vencen|venciendo|con\\s+interes|interes|tasa|por\\s+(?:la\\s+)?cantidad|por\\s+\\$|a\\s+nombre|suscrito|firmado|expedido|con\\s+fecha|el\\s+dia|el\\s+\\d|en\\s+\\w+\\s+pagares|la\\s+deuda|y\\s+(?:vence|el))|$)";

  function extraerLugar(orig, n) {
    const re = new RegExp(
      "\\b(?:lugar(?:\\s+de)?(?:\\s+(?:expedicion|suscripcion|pago|firma))?|expedido\\s+en|expedida\\s+en|suscrito\\s+en|firmado\\s+en|en\\s+la\\s+ciudad\\s+de)" +
      "\\s+(?:es\\s+|en\\s+|sera\\s+)?(.+?)" + CORTE);
    const m = re.exec(n);
    if (!m) return null;
    const ini = m.index + m[0].length - m[1].length;
    const lugar = orig.slice(ini, ini + m[1].length).trim();
    if (!lugar || lugar.length > 120) return null;
    return tituloEspanol(lugar);
  }

  function extraerNombre(orig, n) {
    const re = new RegExp("\\b(?:a\\s+nombre\\s+de|a\\s+cargo\\s+de|deudor(?:a)?(?:\\s+es)?|suscriptor(?:a)?)\\s+(.+?)" + CORTE);
    const m = re.exec(n);
    if (!m) return null;
    const ini = m.index + m[0].length - m[1].length;
    const nombre = orig.slice(ini, ini + m[1].length).trim();
    return nombre && nombre.length <= 150 ? nombre : null;
  }

  /* ---------- Análisis de un fragmento ---------- */

  function analizarBasico(orig) {
    const n = norm(orig);
    const numFechas = fechasNumericas(n);
    const tokens = tokenizar(n).filter(t => !numFechas.some(d => t.i >= d.i && t.f <= d.f));
    const grupos = agruparNumeros(tokens);
    const palFechas = fechasPalabras(tokens, grupos);
    const libres = grupos.filter(g => !palFechas.some(d => g.a <= d.b && g.b >= d.a));

    const fechas = numFechas.concat(palFechas).sort((a, b) => a.i - b.i)
      .map(d => ({ dia: d.dia, mes: d.mes, anio: d.anio, i: d.i, f: d.f, rol: rolDeFecha(n, d) }));

    let monto = null, montoCadaUno = false, cantidad = null;
    const intereses = [];

    libres.forEach((g, k) => {
      const antes = n.slice(Math.max(0, g.i - 45), g.i);
      const despues = n.slice(g.f, g.f + 40);

      if (/^\s*(?:por\s*ciento|porciento|%)/.test(despues)) {
        intereses.push({ valor: g.valor, moratorio: /morator/.test(antes) });
      } else if (/^\s*(?:solo\s+|unico\s+)?(?:pagares?|pagos?|mensualidades|parcialidades|abonos?|exhibiciones|exhibicion|cuotas?|meses|mensuales)\b/.test(despues)) {
        if (g.valor >= 1 && g.valor <= 60 && Number.isInteger(g.valor) && cantidad == null) cantidad = g.valor;
      } else if (/^\s*(?:dias?|anos?|semanas?|horas?|centavos)\b/.test(despues)) {
        /* no es un monto */
      } else if (/pagare\s+(?:numero\s+)?$/.test(antes) && g.valor <= 60) {
        /* es el número de pagaré, no un monto */
      } else if (monto == null && g.valor >= 10) {
        const contexto = /(?:\$|\bpor|monto|total|deuda|cantidad(?:\s+de)?|suma(?:\s+de)?|importe|valor(?:\s+de)?)\s*$/.test(antes)
          || /^\s*(?:pesos|mxn|m\.n)/.test(despues);
        if (contexto || g.valor >= 100) {
          monto = g.valor;
          let resto = n.slice(g.f);
          const sig = libres[k + 1];
          if (sig && /^\s*(?:pesos?\s*)?(?:con|y)?\s*$/.test(n.slice(g.f, sig.i)) &&
              /^\s*centavos/.test(n.slice(sig.f)) && sig.valor < 100) {
            monto += sig.valor / 100;
            resto = n.slice(sig.f);
          }
          montoCadaUno = /^\s*(?:centavos\s*)?(?:pesos\s+)?(?:m\.?n\.?\s*)?(?:cada\s+(?:uno|pagare|mes)|c\/u)/.test(resto.slice(0, 40));
        }
      }
    });

    let interes = null;
    if (intereses.length) {
      const mor = intereses.find(x => x.moratorio);
      interes = (mor || intereses[0]).valor;
    }

    const suscHoy = /(?:suscri\w*|firm\w*|expedi\w*|expid\w*|con\s+fecha(?:\s+de)?|fecha\s+de)\s+(?:el\s+(?:dia\s+)?(?:de\s+)?)?hoy\b/.test(n);

    return {
      monto, montoCadaUno, cantidad, interes, suscHoy, fechas,
      lugar: extraerLugar(orig, n),
      nombre: extraerNombre(orig, n)
    };
  }

  /* Detecta "pagaré uno … pagaré dos …" o "el primero … el segundo …" */
  function marcadores(n) {
    const re = new RegExp(
      "\\bpagare\\s+(?:numero\\s+)?(\\d{1,2}|un|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce)\\b(?!\\s+(?:mil\\b|millon|millones|ciento|cientos|y\\s|por\\s*ciento))" +
      "|\\b(primer[oa]?|segund[oa]|tercer[oa]?|cuart[oa]|quint[oa]|sext[oa]|septim[oa]|octav[oa]|noven[oa]|decim[oa])\\b(?!\\s+de\\s+(?:" + MESES_RE + "))", "g");
    const salida = [];
    let m;
    while ((m = re.exec(n))) {
      const indice = m[1] ? (/^\d/.test(m[1]) ? parseInt(m[1], 10) : UNI.get(m[1])) : ORDINALES.get(m[2]);
      if (indice) salida.push({ i: m.index, indice });
    }
    return salida;
  }

  /* ---------- Interpretación completa ---------- */

  function interpretar(orig) {
    const n = norm(orig);
    const base = analizarBasico(orig);
    const marc = marcadores(n);
    const r = {
      monto: base.monto, montoCadaUno: base.montoCadaUno, cantidad: base.cantidad,
      interes: base.interes, lugar: base.lugar, nombre: base.nombre, suscHoy: base.suscHoy,
      susc: (base.fechas.find(f => f.rol === "susc") || null),
      pagares: []
    };

    if (marc.length) {
      const pre = analizarBasico(orig.slice(0, marc[0].i));
      r.monto = pre.monto; r.montoCadaUno = pre.montoCadaUno; r.cantidad = pre.cantidad;
      marc.forEach((m, k) => {
        const seg = analizarBasico(orig.slice(m.i, k + 1 < marc.length ? marc[k + 1].i : orig.length));
        r.pagares.push({ indice: m.indice, monto: seg.monto, venc: seg.fechas.find(f => f.rol === "venc") || null });
      });
    } else {
      const vencs = base.fechas.filter(f => f.rol === "venc");
      if (vencs.length === 1) r.pagares.push({ indice: null, monto: null, venc: vencs[0] });
      else vencs.forEach((f, k) => r.pagares.push({ indice: k + 1, monto: null, venc: f }));
    }
    return r;
  }

  /* ---------- Comandos de voz ---------- */

  function numeroSuelto(texto) {
    const tk = tokenizar(norm(texto));
    const g = agruparNumeros(tk)[0];
    if (g) return g.valor;
    for (const t of tk) if (ORDINALES.has(t.t)) return ORDINALES.get(t.t);
    return null;
  }

  function detectarComando(orig) {
    const n = norm(orig);
    const limpio = n.replace(/[¿?¡!.,;:]/g, " ").replace(/\s+/g, " ").trim();
    if (!limpio || limpio.split(" ").length > 16) return null;
    const cortesia = "(?:por favor |oye |oiga |ahora |a ver |quiero )?";

    if (new RegExp("^" + cortesia + "(?:si|claro|confirmo|confirmado|correcto|adelante|de acuerdo|esta bien|ok|dale|afirmativo)\\b").test(limpio)) return { tipo: "si" };
    if (new RegExp("^" + cortesia + "(?:no|cancela|cancelar|cancelado|negativo|mejor no)\\b").test(limpio)) return { tipo: "no" };

    const mc = new RegExp("^\\s*" + cortesia + "(?:corrige|corregir|corrijo|cambia|cambiar|cambio|modifica|modificar|edita|editar)\\b\\s*(?:el|la|los|las|mi)?\\s*", "").exec(n.replace(/[¿?¡!,;:]/g, " "));
    if (mc) {
      const m2 = n.replace(/[¿?¡!,;:]/g, " ");
      const resto0 = m2.slice(mc[0].length);
      const base = mc[0].length;
      const campos = [
        ["cantidad", /(?:cantidad|numero)\s+de\s+(?:pagares|pagos)|cuantos\s+pagares|numero\s+de\s+pagos/],
        ["venc", /\bvencimiento\b|\bvence\b|\bfecha\s+de\s+vencimiento\b/],
        ["susc", /\bfecha\s+de\s+(?:suscripcion|expedicion|firma)\b|\bsuscripcion\b|\bfecha\b/],
        ["lugar", /\b(?:lugar(?:\s+de\s+(?:expedicion|pago|firma))?|ciudad|poblacion)\b/],
        ["interes", /\b(?:interes(?:es)?(?:\s+moratorios?)?|tasa|moratorios?)\b/],
        ["total", /\b(?:total|deuda)\b/],
        ["monto", /\b(?:monto|cantidad|importe)\b/]
      ];
      let campo = null, fin = base;
      for (const [nombre, re] of campos) {
        const mm = re.exec(resto0);
        if (mm) { campo = nombre; fin = base + mm.index + mm[0].length; break; }
      }
      let idx = null;
      const mi = /^\s*(?:del?\s+)?pagare\s+(?:numero\s+)?(\w+)/.exec(m2.slice(fin));
      if (mi) {
        idx = /^\d+$/.test(mi[1]) ? parseInt(mi[1], 10) : (UNI.get(mi[1]) || ORDINALES.get(mi[1]) || null);
        fin += mi[0].length;
      }
      let valor = orig.slice(fin).replace(/^[\s,.:]*(?:(?:a|por|es|ahora|que|sea|de|del|para|con)\s+)*/i, "").trim();
      if (valor.length < 2) valor = "";
      return { tipo: "corregir", campo, indice: idx, valor };
    }

    if (/\bpartes\s+iguales\b/.test(limpio) || /^(?:reparte|repartir|repartelo|repartelos)\b/.test(limpio)) return { tipo: "iguales" };
    if (/^(?:los\s+)?(?:vencimientos|fechas)\s+mensuales\b/.test(limpio) || /^vencimientos?\s+(?:cada\s+mes|mensual)/.test(limpio)) return { tipo: "mensuales" };
    if (new RegExp("^" + cortesia + "(?:lee|leer|leeme|lea|repite|repetir|lectura|que\\s+capture|que\\s+llevo|dime\\s+(?:lo\\s+)?que)\\b").test(limpio)) return { tipo: "leer" };
    if (new RegExp("^" + cortesia + "(?:continua|continuar|continuo|siguiente|sigue|seguir|avanza|avanzar)\\b").test(limpio)) return { tipo: "continuar" };
    if (new RegExp("^" + cortesia + "(?:genera|generar|generame|crea|crear|guarda|guardar|finaliza|finalizar)\\b").test(limpio)) return { tipo: "generar" };
    return null;
  }

  /* Interpreta un valor suelto para el campo que se está corrigiendo */
  function valorParaCampo(campo, orig) {
    const n = norm(orig);
    if (campo === "lugar") {
      const t = orig.replace(/^[\s,.:]*(?:(?:es|en|sera)\s+)*/i, "").replace(/[.,;]+$/, "").trim();
      return t && t.length <= 120 ? tituloEspanol(t) : null;
    }
    if (campo === "susc" || campo === "venc") {
      if (campo === "susc" && /\bhoy\b/.test(n)) return { hoy: true };
      const tokens = tokenizar(n);
      const num = fechasNumericas(n);
      const pal = fechasPalabras(tokens.filter(t => !num.some(d => t.i >= d.i && t.f <= d.f)),
        agruparNumeros(tokens.filter(t => !num.some(d => t.i >= d.i && t.f <= d.f))));
      const f = num.concat(pal).sort((a, b) => a.i - b.i)[0];
      return f ? { dia: f.dia, mes: f.mes, anio: f.anio } : null;
    }
    // números (monto, cantidad, interés)
    const b = analizarBasico(orig);
    if (campo === "interes") {
      if (b.interes != null) return b.interes;
    }
    if ((campo === "monto" || campo === "total") && b.monto != null) return b.monto;
    const g = agruparNumeros(tokenizar(n));
    return g.length ? g[0].valor : null;
  }

  /* ---------- Cantidad con letra (igual que numeroALetras() de funciones.php) ---------- */

  const U = ["", "UN", "DOS", "TRES", "CUATRO", "CINCO", "SEIS", "SIETE", "OCHO", "NUEVE", "DIEZ",
    "ONCE", "DOCE", "TRECE", "CATORCE", "QUINCE", "DIECISEIS", "DIECISIETE", "DIECIOCHO", "DIECINUEVE",
    "VEINTE", "VEINTIUN", "VEINTIDOS", "VEINTITRES", "VEINTICUATRO", "VEINTICINCO", "VEINTISEIS",
    "VEINTISIETE", "VEINTIOCHO", "VEINTINUEVE"];
  const D = { 3: "TREINTA", 4: "CUARENTA", 5: "CINCUENTA", 6: "SESENTA", 7: "SETENTA", 8: "OCHENTA", 9: "NOVENTA" };
  const C = { 1: "CIENTO", 2: "DOSCIENTOS", 3: "TRESCIENTOS", 4: "CUATROCIENTOS", 5: "QUINIENTOS",
    6: "SEISCIENTOS", 7: "SETECIENTOS", 8: "OCHOCIENTOS", 9: "NOVECIENTOS" };

  function letrasMenorMil(n) {
    if (n === 100) return "CIEN";
    let texto = "";
    if (n >= 100) { texto = C[Math.floor(n / 100)]; n %= 100; }
    if (n > 0) {
      const resto = n < 30 ? U[n] : D[Math.floor(n / 10)] + (n % 10 ? " Y " + U[n % 10] : "");
      texto = (texto + " " + resto).trim();
    }
    return texto;
  }

  function letrasEntero(n) {
    if (n === 0) return "CERO";
    const partes = [];
    const millones = Math.floor(n / 1000000);
    const miles = Math.floor((n % 1000000) / 1000);
    const unidades = n % 1000;
    if (millones > 0) partes.push(millones === 1 ? "UN MILLON" : letrasEntero(millones) + " MILLONES");
    if (miles > 0) partes.push(miles === 1 ? "MIL" : letrasMenorMil(miles) + " MIL");
    if (unidades > 0) partes.push(letrasMenorMil(unidades));
    return partes.join(" ");
  }

  function numeroALetras(importe) {
    const cent = Math.round(Number(importe) * 100);
    const enteros = Math.floor(cent / 100);
    const centavos = cent % 100;
    const moneda = (enteros > 0 && enteros % 1000000 === 0) ? "DE PESOS" : (enteros === 1 ? "PESO" : "PESOS");
    return letrasEntero(enteros) + " " + moneda + " " + dosDigitos(centavos) + "/100 M.N.";
  }

  /* "CINCUENTA MIL PESOS 00/100 M.N." → "cincuenta mil pesos 00/100 M.N." (para mostrar y leer) */
  function letraLegible(importe) {
    return numeroALetras(importe).toLowerCase().replace("m.n.", "M.N.");
  }


  /* ====================================================================
     Campos de formularios (deudor, expediente, búsqueda)
     ==================================================================== */

  /* Cambia números dichos con palabras por cifras: "cinco de mayo número veinte" → "5 de mayo número 20" */
  function convertirNumeros(orig) {
    const n = norm(orig);
    const tk = tokenizar(n);
    const grupos = agruparNumeros(tk);
    let salida = "", pos = 0;
    for (const g of grupos) {
      if (g.a === g.b && (tk[g.a].t === "un" || tk[g.a].t === "una")) continue;   // artículo, no número
      salida += orig.slice(pos, g.i) + String(g.valor);
      pos = g.f;
    }
    return salida + orig.slice(pos);
  }

  const PALABRAS_CHICAS = new Set(["de", "del", "la", "las", "los", "y", "e", "el", "en", "con", "a"]);
  /* Mayúscula inicial en cada palabra; respeta cifras y siglas ya escritas (INE, 5A) */
  function titulo(texto) {
    return texto.trim().split(/\s+/).map((p, i) => {
      if (/\d/.test(p) || /[A-ZÁÉÍÓÚÑ]{2,}/.test(p)) return p;
      const bajo = p.toLowerCase();
      if (i > 0 && PALABRAS_CHICAS.has(norm(bajo))) return bajo;
      return bajo.charAt(0).toUpperCase() + bajo.slice(1);
    }).join(" ");
  }

  const quitarFinal = t => t.replace(/[\s.,;:]+$/g, "").trim();

  function limpiarNombre(orig) {
    let t = orig.replace(/^\s*(?:el\s+)?(?:nombre(?:\s+completo)?|se\s+llama|deudor(?:a)?)(?:\s+es)?\s+/i, "");
    t = t.replace(/[^\p{L}.'’\- ]/gu, " ").replace(/\s+/g, " ");
    return titulo(quitarFinal(t));
  }

  function limpiarDomicilio(orig) {
    let t = orig.replace(/^\s*(?:el\s+)?(?:domicilio|direccion|dirección)(?:\s+es)?\s+/i, "")
                .replace(/^\s*(?:con\s+domicilio\s+en|vive\s+en|ubicad[oa]\s+en)\s+/i, "");
    t = convertirNumeros(t);
    t = titulo(quitarFinal(t));
    // abreviaturas que caben mejor en el pagaré
    t = t.replace(/\bAvenida\b/g, "Av.").replace(/\bBoulevard\b/g, "Blvd.").replace(/\bColonia\b/g, "Col.")
         .replace(/\bFraccionamiento\b/g, "Fracc.").replace(/\bN[uú]mero\b/g, "No.").replace(/\bDepartamento\b/g, "Depto.");
    t = t.replace(/,?\s+(Col\.|Fracc\.)/g, ", $1");
    return t;
  }

  function limpiarPoblacion(orig) {
    let t = orig.replace(/^\s*(?:el\s+)?(?:poblaci[oó]n|ciudad|municipio|localidad|vive\s+en|en)(?:\s+(?:es|de))?\s+/i, "");
    return titulo(quitarFinal(t.replace(/[^\p{L}.,'’\- ]/gu, " ").replace(/\s+/g, " ")));
  }

  /* "dos dos dos seis cero cinco tres dos uno cuatro" / "222 605 3214" → "222 605 3214" */
  function limpiarTelefono(orig) {
    const tk = tokenizar(norm(orig));
    let d = "";
    for (let k = 0; k < tk.length; k++) {
      const t = tk[k].t;
      if (t === "cero") d += "0";
      else if (/^\d/.test(t)) d += t.replace(/\D/g, "");
      else if (DEC.has(t) && tk[k + 1] && tk[k + 1].t === "y" && tk[k + 2] && UNI.has(tk[k + 2].t) && UNI.get(tk[k + 2].t) < 10) {
        d += String(DEC.get(t) + UNI.get(tk[k + 2].t)); k += 2;
      } else if (UNI.has(t)) d += String(UNI.get(t));
      else if (DEC.has(t)) d += String(DEC.get(t));
      else if (CEN.has(t)) d += String(CEN.get(t));
    }
    return d.length === 10 ? d.slice(0, 3) + " " + d.slice(3, 6) + " " + d.slice(6) : d;
  }

  const LETRAS = { be: "B", ce: "C", de: "D", efe: "F", ge: "G", hache: "H", jota: "J", ka: "K", ele: "L", eme: "M",
    ene: "N", pe: "P", cu: "Q", erre: "R", ese: "S", te: "T", uve: "V", equis: "X", ye: "Y", zeta: "Z", zeda: "Z" };

  /* "exp dos mil veintiséis cero catorce" → "EXP-2026-014" ; "e equis pe guion 2026 guion 014" → "EXP-2026-014" */
  function limpiarCodigo(orig) {
    const n = norm(orig);
    const tk = [];
    const re = /\d+(?:[.,]\d+)*|[a-z]+|[-\/._]/g;
    let m;
    while ((m = re.exec(n))) tk.push({ t: m[0], i: m.index, f: m.index + m[0].length });
    const partes = [];       // {g: texto} grupo  |  {s: símbolo}
    const nuevoGrupo = (texto, tipo) => partes.push({ g: texto, tipo });
    for (let k = 0; k < tk.length; k++) {
      const t = tk[k].t, ult = partes[partes.length - 1];
      if (/^[-\/._]$/.test(t)) { partes.push({ s: t }); continue; }
      if (t === "guion" || t === "menos" || t === "raya" || t === "rayita") { partes.push({ s: "-" }); continue; }
      if (t === "diagonal" || t === "barra" || t === "slash") { partes.push({ s: "/" }); continue; }
      if (t === "punto") { partes.push({ s: "." }); continue; }
      if (t === "espacio") continue;
      if (t === "cero") {
        if (ult && ult.g !== undefined && ult.tipo === "cero") ult.g += "0"; else nuevoGrupo("0", "cero");
        continue;
      }
      if (/^\d/.test(t)) {
        const dig = t.replace(/\D/g, "");
        if (ult && ult.g !== undefined && ult.tipo === "cero") ult.g += dig; else nuevoGrupo(dig, "num");
        continue;
      }
      if (esNum(t)) {
        const b = extenderGrupo(tk, k);
        const dig = String(Math.round(valorTokens(tk.slice(k, b + 1))));
        if (ult && ult.g !== undefined && ult.tipo === "cero") ult.g += dig; else nuevoGrupo(dig, "num");
        k = b;
        continue;
      }
      const letra = t.length === 1 ? t.toUpperCase() : LETRAS[t];
      if (letra) {
        if (ult && ult.g !== undefined && ult.tipo === "letras") ult.g += letra; else nuevoGrupo(letra, "letras");
        continue;
      }
      nuevoGrupo(t.toUpperCase(), "palabra");
    }
    let salida = "";
    partes.forEach((p, i) => {
      if (p.s) salida += p.s;
      else {
        const prev = partes[i - 1];
        if (prev && prev.g !== undefined) salida += "-";   // sin símbolo dicho: se separa con guion
        salida += p.g;
      }
    });
    return salida.replace(/^[-\/._]+|[-\/._]+$/g, "").slice(0, 60);
  }

  function limpiarCampo(tipo, texto) {
    switch (tipo) {
      case "nombre": return limpiarNombre(texto);
      case "domicilio": return limpiarDomicilio(texto);
      case "poblacion": return limpiarPoblacion(texto);
      case "telefono": return limpiarTelefono(texto);
      case "codigo": return limpiarCodigo(texto);
      default: return quitarFinal(texto);
    }
  }

  /* Un dictado completo del deudor: "Mauricio Solís Ruiz, domicilio calle cinco de mayo 20, población Puebla, teléfono 222 605 3214" */
  function separarDeudor(orig) {
    const n = norm(orig);
    const marcas = [
      ["nombre", /\b(?:nombre(?:\s+completo)?|se\s+llama|deudor(?:a)?)\b(?:\s+es)?/g],
      ["domicilio", /\b(?:domicilio|direccion|vive\s+en|ubicad[oa]\s+en)\b(?:\s+es)?/g],
      ["poblacion", /\b(?:poblacion|ciudad|municipio|localidad)\b(?:\s+es)?/g],
      ["telefono", /\b(?:telefono|celular|tel)\b(?:\s+(?:es|numero))?/g]
    ];
    const hallazgos = [];
    for (const [campo, re] of marcas) {
      let m;
      while ((m = re.exec(n))) hallazgos.push({ campo, i: m.index, f: m.index + m[0].length });
    }
    hallazgos.sort((a, b) => a.i - b.i);
    const salida = {};
    const poner = (campo, texto) => {
      const v = limpiarCampo(campo, texto);
      if (v && !salida[campo]) salida[campo] = v;
    };
    if (!hallazgos.length) { poner("nombre", orig); return salida; }
    const antes = orig.slice(0, hallazgos[0].i).trim();
    if (antes && !hallazgos.some(h => h.campo === "nombre")) poner("nombre", antes);
    hallazgos.forEach((h, k) => poner(h.campo, orig.slice(h.f, k + 1 < hallazgos.length ? hallazgos[k + 1].i : orig.length)));
    return salida;
  }

  const CAMPOS_FORM = "nombre|domicilio|direccion|poblacion|ciudad|municipio|telefono|celular|codigo";
  function claveCampo(p) {
    return { direccion: "domicilio", ciudad: "poblacion", municipio: "poblacion", celular: "telefono" }[p] || p;
  }

  /* Comandos de los formularios: guardar, borrar el nombre, corregir el domicilio, sí/no, leer */
  function detectarComandoForm(orig) {
    const n = norm(orig);
    const limpio = n.replace(/[¿?¡!.,;:]/g, " ").replace(/\s+/g, " ").trim();
    if (!limpio || limpio.split(" ").length > 14) return null;
    const cort = "(?:por favor |oye |oiga |ahora |a ver |quiero )?";

    let m = new RegExp("^" + cort + "(?:borra|borrar|limpia|limpiar|elimina|eliminar|quita|quitar)\\s+(?:el |la |los |las |lo )?(" + CAMPOS_FORM + "|todo|campos)\\b").exec(limpio);
    if (m) return { tipo: "borrar", campo: m[1] === "todo" || m[1] === "campos" ? "todo" : claveCampo(m[1]) };

    m = new RegExp("^" + cort + "(?:corrige|corregir|cambia|cambiar|modifica|modificar|repite|repetir)\\s+(?:el |la |mi )?(" + CAMPOS_FORM + ")\\b").exec(limpio);
    if (m) {
      const inicio = n.indexOf(m[1], 0) + m[1].length;
      let valor = orig.slice(inicio).replace(/^[\s,.:]*(?:(?:a|por|es|ahora|que|sea|de|del|para|con)\s+)*/i, "").trim();
      return { tipo: "corregir", campo: claveCampo(m[1]), valor: valor.length < 2 ? "" : valor };
    }

    if (new RegExp("^" + cort + "(?:guarda|guardar|guardalo|crea|crear|agrega|agregar|registra|registrar|termina|terminar|finaliza|finalizar)\\b").test(limpio)) return { tipo: "guardar" };
    const c = detectarComando(orig);
    if (c && (c.tipo === "si" || c.tipo === "no" || c.tipo === "leer")) return c;
    return null;
  }

  return {
    norm, interpretar, detectarComando, valorParaCampo, resolverFecha, fechaLarga,
    numeroALetras, letraLegible, numeroSuelto, tituloEspanol,
    limpiarCampo, separarDeudor, detectarComandoForm, convertirNumeros
  };
});
