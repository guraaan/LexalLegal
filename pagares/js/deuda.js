/* ============ Paso 2 de deuda.php: reparto, restantes y fechas ============ */
(function () {
  const form = document.getElementById("form-pagares");
  if (!form) return;

  const totalCent = Math.round(parseFloat(form.dataset.total) * 100);
  const montos = [...form.querySelectorAll(".monto-pagare")];
  const fechas = [...form.querySelectorAll(".fecha-vencimiento")];
  const fechaExp = document.getElementById("fecha_expedicion");

  const aCentavos = txt => {
    const n = parseFloat(String(txt).replace(/[,$\s]/g, ""));
    return isNaN(n) ? 0 : Math.round(n * 100);
  };
  const pesos = cent => "$" + (cent / 100).toLocaleString("es-MX", {minimumFractionDigits: 2, maximumFractionDigits: 2});

  /* Muestra cuánto falta por repartir después de cada pagaré */
  function actualizarRestantes() {
    let acumulado = 0;
    montos.forEach((input, i) => {
      acumulado += aCentavos(input.value);
      const restante = totalCent - acumulado;
      const div = document.getElementById("restante-" + i);
      div.classList.remove("excede", "justo");
      if (restante < 0) {
        div.classList.add("excede");
        div.textContent = "Te pasaste por " + pesos(-restante);
      } else if (restante === 0 && i === montos.length - 1) {
        div.classList.add("justo");
        div.textContent = "Cuadra con el total";
      } else {
        div.textContent = "Restante después de este: " + pesos(restante);
      }
    });
  }

  /* Reparte el total en partes iguales; el último absorbe los centavos sobrantes */
  function repartirIguales() {
    const n = montos.length, base = Math.floor(totalCent / n);
    montos.forEach((input, i) => {
      const cent = i === n - 1 ? totalCent - base * (n - 1) : base;
      input.value = (cent / 100).toFixed(2);
    });
    actualizarRestantes();
  }

  /* Suma meses sin saltarse de mes (31 ene + 1 mes = 28 feb) */
  function sumarMeses(iso, meses) {
    const [a, m, d] = iso.split("-").map(Number);
    const primero = new Date(a, m - 1 + meses, 1);
    const ultimo = new Date(primero.getFullYear(), primero.getMonth() + 1, 0).getDate();
    primero.setDate(Math.min(d, ultimo));
    const z = n => String(n).padStart(2, "0");
    return primero.getFullYear() + "-" + z(primero.getMonth() + 1) + "-" + z(primero.getDate());
  }

  function fechasMensuales() {
    if (!fechaExp.value) return;
    fechas.forEach((input, i) => { input.value = sumarMeses(fechaExp.value, i + 1); });
  }

  /* Los vencimientos no pueden ser anteriores a la fecha de suscripción */
  function restringirFechas() {
    fechas.forEach(input => { input.min = fechaExp.value; });
  }

  montos.forEach(i => i.addEventListener("input", actualizarRestantes));
  fechaExp.addEventListener("change", restringirFechas);
  document.getElementById("btn-iguales").addEventListener("click", repartirIguales);
  document.getElementById("btn-fechas").addEventListener("click", fechasMensuales);

  restringirFechas();
  actualizarRestantes();
})();
