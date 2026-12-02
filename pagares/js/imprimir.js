/* ============ Vista de pagarés: ajusta la hoja de 23 cm al ancho de la pantalla ============ */
(function () {
  const hojas = [...document.querySelectorAll(".pagare-wrap")];
  if (!hojas.length) return;

  function ajustar() {
    const disponible = document.documentElement.clientWidth - 24;
    hojas.forEach(wrap => {
      const bloque = wrap.firstElementChild;
      bloque.style.transform = "none";
      const ancho = bloque.offsetWidth, alto = bloque.offsetHeight;
      const escala = Math.min(1, disponible / ancho);
      bloque.style.transform = "scale(" + escala + ")";
      wrap.style.width = ancho * escala + "px";
      wrap.style.height = alto * escala + "px";
    });
  }

  window.addEventListener("resize", ajustar);
  window.addEventListener("load", ajustar);
  ajustar();

  document.getElementById("btn-imprimir").addEventListener("click", () => window.print());
})();
