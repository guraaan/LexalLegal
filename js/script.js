/* ============ JS 1. DATOS ============ */
const EQUIPO=[
  {nombre:"Mariana Ortega",rol:"Socia fundadora",texto:"Especialista en derecho corporativo y rondas de inversión.",foto:"https://i.pravatar.cc/110?img=47"},
  {nombre:"Andrés Villalobos",rol:"Propiedad intelectual",texto:"Protege marcas, software y obras creativas desde hace 10 años.",foto:"https://i.pravatar.cc/110?img=12"},
  {nombre:"Camila Reyes",rol:"Contratos y privacidad",texto:"Traduce el lenguaje legal a palabras que todos entienden.",foto:"https://i.pravatar.cc/110?img=32"}
];

/* ============ JS 2. EQUIPO (se genera desde los datos) ============ */
document.getElementById("equipoLista").innerHTML=EQUIPO.map(p=>
  `<article class="tarjeta tarjeta--persona"><img src="${p.foto}" width="110" height="110" alt="Foto de ${p.nombre}" style="border-radius:50%;object-fit:cover"><h3>${p.nombre}</h3><div class="rol">${p.rol}</div><p>${p.texto}</p></article>`).join("");

/* ============ JS 3. MENÚ MÓVIL ============ */
const menuBtn=document.getElementById("menuBtn"),nav=document.getElementById("nav");
function alternarMenu(abrir){
  nav.classList.toggle("abierto",abrir);
  menuBtn.setAttribute("aria-expanded",abrir);
}
menuBtn.addEventListener("click",()=>alternarMenu(!nav.classList.contains("abierto")));
nav.addEventListener("click",e=>{if(e.target.tagName==="A")alternarMenu(false)});

/* ============ JS 4. ENLACE ACTIVO AL DESPLAZARSE ============ */
const enlaces=[...nav.querySelectorAll("a")];
const observador=new IntersectionObserver(entradas=>{
  entradas.forEach(en=>{
    if(en.isIntersecting){enlaces.forEach(a=>a.classList.toggle("activo",a.getAttribute("href")==="#"+en.target.id))}
  });
},{rootMargin:"-45% 0px -50% 0px"});
document.querySelectorAll("main section[id]").forEach(s=>observador.observe(s));

/* ============ JS 6. FORMULARIO CON VALIDACIÓN ============ */
const form=document.getElementById("formulario"),exito=document.getElementById("exito");
const reglas={
  nombre:v=>v.trim().length>=3||"Escribe tu nombre completo.",
  correo:v=>/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)||"Escribe un correo válido, por ejemplo nombre@correo.com.",
  tema:v=>v!==""||"Selecciona una opción.",
  mensaje:v=>v.trim().length>=15||"Cuéntanos un poco más (mínimo 15 caracteres)."
};
function validar(campo){
  const res=reglas[campo.name](campo.value),caja=campo.closest(".campo");
  caja.classList.toggle("invalido",res!==true);
  caja.querySelector(".error").textContent=res===true?"":res;
  return res===true;
}
form.querySelectorAll("input,select,textarea").forEach(c=>c.addEventListener("blur",()=>validar(c)));
form.addEventListener("submit",e=>{
  e.preventDefault();
  const valido=[...form.elements].filter(c=>c.name).map(validar).every(Boolean);
  exito.classList.toggle("visible",valido);
  if(valido)form.reset();
});

/* ============ JS 7. TEMA CLARO / OSCURO Y AÑO ============ */
document.getElementById("btnTema").addEventListener("click",()=>{
  const r=document.documentElement,oscuro=getComputedStyle(r).getPropertyValue("--fondo").trim()==="#0c1714";
  r.setAttribute("data-theme",oscuro?"light":"dark");
});
document.getElementById("anio").textContent=new Date().getFullYear();

/* El service worker, la instalación y el modo sin conexión están en js/pwa.js */
