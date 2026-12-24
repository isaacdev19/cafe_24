/* Café 24 – tienda online
   Catálogo: /data/productos.json · Pago: Mercado Pago Checkout Pro (/api/crear-pago.php).
   Páginas: tienda (index.html, con carrito lateral de vista previa) y checkout (/checkout/).
   El carrito vive en el navegador; el servidor recalcula los precios antes de cobrar. */
(function () {
  "use strict";

  var CFG = window.CAFE24_CONFIG || {};
  var CART_KEY = "cafe24_cart_v2";
  var PAGE = document.body.getAttribute("data-page") || "tienda";

  var state = { catalog: null, products: [], filter: "all" };

  /* ---------- utilidades ---------- */
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function money(v) {
    try { return new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(v); }
    catch (e) { return "$" + Math.round(v).toLocaleString("es-CO"); }
  }
  function asset(path) {
    if (!path) return "";
    return /^(https?:)?\/\//.test(path) || path.charAt(0) === "/" ? path : "/" + path;
  }
  function toast(msg) {
    var t = $("[data-toast]"); if (!t) return;
    t.textContent = msg; t.hidden = false; t.classList.add("is-in");
    clearTimeout(toast._t); toast._t = setTimeout(function () { t.classList.remove("is-in"); setTimeout(function () { t.hidden = true; }, 250); }, 2600);
  }
  function lineKey(l) { return l.producto + "|" + l.presentacion + "|" + l.molienda; }
  function lineDetail(l) { return [l.presentacion, l.molienda].filter(Boolean).join(" · "); }

  function safe(name, fn) {
    try { return fn(); } catch (e) { if (window.console) console.warn("Café 24 · " + name + ":", e); }
  }

  /* ---------- entradas suaves al hacer scroll ---------- */
  var revealIO = null;
  function initReveal(root) {
    var items = $$(".reveal:not([data-reveal-bound])", root || document);
    if (!items.length) return;
    items.forEach(function (el) { el.setAttribute("data-reveal-bound", "1"); });
    if (!("IntersectionObserver" in window)) { items.forEach(function (el) { el.classList.add("is-visible"); }); return; }
    if (!revealIO) {
      revealIO = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add("is-visible"); revealIO.unobserve(e.target); } });
      }, { threshold: 0.01, rootMargin: "0px 0px -2% 0px" });
    }
    items.forEach(function (el) { revealIO.observe(el); });
    // Red de seguridad: nada se queda oculto aunque el observador falle
    setTimeout(function () { items.forEach(function (el) { el.classList.add("is-visible"); }); }, 6000);
  }

  /* ---------- contacto y menú ---------- */
  function setupContactLinks() {
    $$("[data-whatsapp]").forEach(function (a) {
      var text = a.getAttribute("data-wa-text") || CFG.whatsappText || "";
      if (CFG.whatsapp) {
        a.href = "https://wa.me/" + CFG.whatsapp + "?text=" + encodeURIComponent(text);
        a.target = "_blank"; a.rel = "noopener";
      } else {
        a.href = "mailto:" + (CFG.email || "") + "?subject=" + encodeURIComponent("Pedido Café 24") + "&body=" + encodeURIComponent(text);
      }
    });
    var lbl = $("[data-whatsapp-label]");
    if (lbl && CFG.whatsapp) lbl.textContent = "WhatsApp +" + CFG.whatsapp.replace(/^(\d{2})(\d{3})(\d{3})(\d+)$/, "$1 $2 $3 $4");
    $$("[data-year]").forEach(function (y) { y.textContent = new Date().getFullYear(); });
  }
  function setupMenu() {
    var btn = $("[data-menu]"), nav = $("#nav");
    if (!btn || !nav) return;
    btn.addEventListener("click", function () {
      var open = nav.classList.toggle("is-open");
      btn.setAttribute("aria-expanded", open ? "true" : "false");
    });
    $$("a", nav).forEach(function (a) { a.addEventListener("click", function () { nav.classList.remove("is-open"); btn.setAttribute("aria-expanded", "false"); }); });
  }

  /* ---------- catálogo ---------- */
  async function loadCatalog() {
    var r = await fetch(CFG.catalogUrl || "/data/productos.json", { cache: "no-cache" });
    if (!r.ok) throw new Error("HTTP " + r.status);
    var data = await r.json();
    state.catalog = data;
    state.products = (data.productos || []).filter(function (p) { return p.activo !== false; });
  }
  function findProduct(id) { return state.products.filter(function (p) { return p.id === id; })[0] || null; }
  function priceOf(p, presentacion) {
    var o = ((p && p.presentaciones) || []).filter(function (x) { return x.nombre === presentacion; })[0];
    return o ? o.precio : null;
  }

  /* ---------- carrito (compartido) ---------- */
  function readCart() {
    try { var c = JSON.parse(localStorage.getItem(CART_KEY) || "[]"); return Array.isArray(c) ? c : []; } catch (e) { return []; }
  }
  function validLines() {
    return readCart().filter(function (l) {
      var p = findProduct(l.producto);
      if (!p || priceOf(p, l.presentacion) == null) return false;
      var mol = p.moliendas || [];
      return mol.length ? mol.indexOf(l.molienda) !== -1 : !l.molienda;
    });
  }
  function writeCart(c) {
    try { localStorage.setItem(CART_KEY, JSON.stringify(c)); } catch (e) { /* sin almacenamiento */ }
    render();
  }
  function addToCart(sel, qty) {
    var c = readCart(), k = lineKey(sel);
    var line = c.filter(function (l) { return lineKey(l) === k; })[0];
    if (line) line.cantidad = Math.min(20, line.cantidad + qty);
    else c.push({ producto: sel.producto, presentacion: sel.presentacion, molienda: sel.molienda, cantidad: qty });
    writeCart(c);
  }
  function setQty(key, qty) {
    writeCart(readCart().map(function (l) { if (lineKey(l) === key) l.cantidad = qty; return l; }).filter(function (l) { return l.cantidad > 0; }));
  }
  function totals(lines) {
    var subtotal = lines.reduce(function (s, l) { return s + priceOf(findProduct(l.producto), l.presentacion) * l.cantidad; }, 0);
    if (PAGE === "checkout" && ship.mode === "envia") {
      var opt = selectedShip();
      return { subtotal: subtotal, envio: opt ? opt.precio : 0, porConfirmar: false, pendiente: !opt, total: subtotal + (opt ? opt.precio : 0), texto: "" };
    }
    var env = (state.catalog && state.catalog.envio) || {};
    var porConfirmar = !!env.por_confirmar;
    var envio = porConfirmar ? 0 : (env.costo || 0);
    if (!porConfirmar && env.gratis_desde != null && subtotal >= env.gratis_desde) envio = 0;
    return { subtotal: subtotal, envio: envio, porConfirmar: porConfirmar, total: subtotal + envio, texto: env.texto_por_confirmar || "" };
  }
  function linesHTML(lines, compact) {
    return lines.map(function (l) {
      var p = findProduct(l.producto), price = priceOf(p, l.presentacion), k = lineKey(l);
      return '<div class="line' + (compact ? " line--compact" : "") + '">' +
        '<div class="line__img">' + (p.imagen ? '<img src="' + esc(asset(p.imagen)) + '" alt="" loading="lazy">' : '<img src="/assets/img/emblema.svg" alt="">') + "</div>" +
        '<div class="line__info"><strong>' + esc(p.nombre) + "</strong><small>" + esc(lineDetail(l)) + "</small>" +
        '<div class="qty"><button type="button" aria-label="Quitar uno" data-qty="' + esc(k) + '" data-d="-1">−</button><span>' + l.cantidad + '</span><button type="button" aria-label="Agregar uno" data-qty="' + esc(k) + '" data-d="1">+</button></div></div>' +
        '<div class="line__right"><strong>' + money(price * l.cantidad) + '</strong><button type="button" class="link-btn" data-remove="' + esc(k) + '">Quitar</button></div>' +
        "</div>";
    }).join("");
  }
  function bindLines(root) {
    $$("[data-qty]", root).forEach(function (b) {
      b.addEventListener("click", function () {
        var k = b.getAttribute("data-qty");
        var line = readCart().filter(function (l) { return lineKey(l) === k; })[0];
        if (line) setQty(k, Math.min(20, line.cantidad + parseInt(b.getAttribute("data-d"), 10)));
      });
    });
    $$("[data-remove]", root).forEach(function (b) { b.addEventListener("click", function () { setQty(b.getAttribute("data-remove"), 0); }); });
  }
  function updateCount(lines) {
    var count = lines.reduce(function (n, l) { return n + l.cantidad; }, 0);
    $$("[data-cart-count]").forEach(function (el) { el.textContent = count; el.classList.toggle("is-empty", count === 0); });
  }

  /* ================= Página: tienda ================= */
  function renderFilters() {
    var box = $("[data-filters]"); if (!box) return;
    var cats = [];
    state.products.forEach(function (p) { if (p.categoria && cats.indexOf(p.categoria) === -1) cats.push(p.categoria); });
    if (cats.length < 2) { box.innerHTML = ""; return; }
    var all = [{ k: "all", t: "Todos" }].concat(cats.map(function (c) { return { k: c, t: c }; }));
    box.innerHTML = all.map(function (f) {
      return '<button type="button" role="tab" class="chip-filter' + (state.filter === f.k ? " is-active" : "") + '" aria-selected="' + (state.filter === f.k) + '" data-filter="' + esc(f.k) + '">' + esc(f.t) + "</button>";
    }).join("");
    $$("[data-filter]", box).forEach(function (b) {
      b.addEventListener("click", function () { state.filter = b.getAttribute("data-filter"); renderFilters(); renderProducts(); });
    });
  }

  function cardHTML(p) {
    var pres = p.presentaciones || [], mol = p.moliendas || [];
    var sizes = pres.length > 1
      ? '<div class="card__sizes" role="radiogroup" aria-label="Presentación">' + pres.map(function (o, i) {
          return '<button type="button" class="size-chip' + (i === 0 ? " is-active" : "") + '" role="radio" aria-checked="' + (i === 0) + '" data-pres="' + esc(o.nombre) + '">' + esc(o.nombre) + "</button>";
        }).join("") + "</div>"
      : "";
    var sid = "mol_" + p.id;
    var grind = mol.length
      ? '<label class="field" for="' + esc(sid) + '"><span class="field__label">Molienda</span><span class="field__control"><select id="' + esc(sid) + '" data-mol>' +
        mol.map(function (m) { return "<option>" + esc(m) + "</option>"; }).join("") +
        '</select><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span></label>'
      : "";
    var img = p.imagen ? '<img src="' + esc(asset(p.imagen)) + '" alt="' + esc(p.nombre) + '" loading="lazy" onerror="this.parentNode.classList.add(\'is-empty\'); this.remove();">' : "";
    return '<article class="card reveal" style="--d:' + (cardHTML.i++ * 0.08) + 's" data-product="' + esc(p.id) + '">' +
      '<div class="card__media' + (p.imagen ? "" : " is-empty") + '">' + img + '<img class="card__placeholder" src="/assets/img/emblema.svg" alt="" aria-hidden="true">' +
      (p.etiqueta ? '<span class="ribbon">' + esc(p.etiqueta) + "</span>" : "") + "</div>" +
      '<div class="card__body"><h3>' + esc(p.nombre) + "</h3>" +
      (p.descripcion ? '<p class="card__desc">' + esc(p.descripcion) + "</p>" : "") +
      sizes + grind +
      '<div class="card__buy"><div class="card__price"><strong data-price></strong><small data-unit></small></div>' +
      '<button type="button" class="btn btn--primary btn--sm" data-add><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>Agregar</button></div>' +
      "</div></article>";
  }
  cardHTML.i = 0;
  function cardSelection(card, p) {
    var active = $(".size-chip.is-active", card);
    var pres = active ? active.getAttribute("data-pres") : (p.presentaciones[0] && p.presentaciones[0].nombre);
    var sel = $("[data-mol]", card);
    return { producto: p.id, presentacion: pres, molienda: sel ? sel.value : "" };
  }
  function updateCard(card, p) {
    var s = cardSelection(card, p), price = priceOf(p, s.presentacion);
    $("[data-price]", card).textContent = price != null ? money(price) : "—";
    $("[data-unit]", card).textContent = "COP" + (s.presentacion ? " · " + s.presentacion : "");
  }
  function renderProducts() {
    var grid = $("[data-products]"); if (!grid) return;
    var items = state.products.filter(function (p) { return state.filter === "all" || p.categoria === state.filter; });
    cardHTML.i = 0;
    grid.innerHTML = items.map(cardHTML).join("");
    grid.classList.toggle("is-single", items.length === 1);
    grid.classList.toggle("is-pair", items.length === 2);
    $$(".card", grid).forEach(function (card) {
      var p = findProduct(card.getAttribute("data-product"));
      updateCard(card, p);
      $$(".size-chip", card).forEach(function (chip) {
        chip.addEventListener("click", function () {
          $$(".size-chip", card).forEach(function (c) { c.classList.remove("is-active"); c.setAttribute("aria-checked", "false"); });
          chip.classList.add("is-active"); chip.setAttribute("aria-checked", "true");
          updateCard(card, p);
        });
      });
      var sel = $("[data-mol]", card); if (sel) sel.addEventListener("change", function () { updateCard(card, p); });
      $("[data-add]", card).addEventListener("click", function () {
        addToCart(cardSelection(card, p), 1);
        toast(p.nombre + " agregado al carrito");
        openCart();
      });
    });
    initReveal(grid);
  }

  function renderDrawer() {
    var lines = validLines();
    updateCount(lines);
    var body = $("[data-cart-items]"); if (!body) return;
    if (!lines.length) {
      body.innerHTML = '<div class="cart-empty"><img src="/assets/img/emblema.svg" alt="" width="72" height="72"><p>Tu carrito está vacío.</p><a class="btn btn--outline btn--sm" href="#tienda" data-close-cart>Ver café</a></div>';
      bindClose(body);
    } else {
      body.innerHTML = linesHTML(lines, false);
      bindLines(body);
    }
    $("[data-cart-subtotal]").textContent = money(totals(lines).subtotal);
    var go = $("[data-go-checkout]");
    go.classList.toggle("is-disabled", !lines.length);
    go.setAttribute("aria-disabled", lines.length ? "false" : "true");
  }
  function openCart() {
    var d = $("[data-drawer]"); if (!d) return;
    d.hidden = false;
    requestAnimationFrame(function () { d.classList.add("is-open"); });
    document.body.classList.add("no-scroll");
  }
  function closeCart() {
    var d = $("[data-drawer]"); if (!d) return;
    d.classList.remove("is-open");
    document.body.classList.remove("no-scroll");
    setTimeout(function () { d.hidden = true; }, 250);
  }
  function bindClose(root) { $$("[data-close-cart]", root).forEach(function (b) { b.addEventListener("click", closeCart); }); }

  /* ================= Página: checkout ================= */
  var FIELD_LABELS = { nombre: "nombre completo", email: "correo", telefono: "celular", documento: "cédula o NIT", departamento: "departamento", ciudad: "ciudad", barrio: "barrio", direccion: "dirección" };

  /* ---------- Envíos (Envia.com) ---------- */
  // mode: "desconocido" hasta la primera cotización; "envia" si el servidor cotiza; "fijo" si no hay integración.
  var ship = { mode: "desconocido", key: "", options: [], selected: "", loading: false, seq: 0, timer: null };
  function selectedShip() {
    return ship.options.filter(function (o) { return o.id === ship.selected; })[0] || null;
  }
  function shipKey(dep, city, lines) {
    return dep + "|" + city.toLowerCase() + "|" + lines.map(function (l) { return l.producto + ":" + l.presentacion + ":" + l.cantidad; }).sort().join(",");
  }
  function shipBox(html) { var b = $("[data-ship-box]"); if (b) b.innerHTML = html; }
  function renderShipOptions(data) {
    if (!ship.options.length) {
      shipBox('<p class="ship__msg">' + esc(data && data.mensaje || "No hay opciones de envío para esa ciudad.") + "</p>");
      return;
    }
    shipBox((data && data.ciudad ? '<p class="ship__city">Envío a <strong>' + esc(titleCase(data.ciudad)) + "</strong></p>" : "") +
      '<div class="ship__list" role="radiogroup" aria-label="Opciones de envío">' +
      ship.options.map(function (o) {
        return '<label class="ship__opt' + (o.id === ship.selected ? " is-selected" : "") + '">' +
          '<input type="radio" name="envio_opcion" value="' + esc(o.id) + '"' + (o.id === ship.selected ? " checked" : "") + ">" +
          '<span class="ship__info"><strong>' + esc(o.transportadora) + "</strong>" +
          (o.etiqueta ? ' <em class="ship__tag">' + esc(o.etiqueta) + "</em>" : "") +
          '<small>' + esc([o.servicio, o.dias].filter(Boolean).join(" · ")) + "</small></span>" +
          '<span class="ship__price">' + money(o.precio) + "</span></label>";
      }).join("") + "</div>");
    $$("[data-ship-box] input[type=radio]").forEach(function (r) {
      r.addEventListener("change", function () {
        ship.selected = r.value;
        $$("[data-ship-box] .ship__opt").forEach(function (l) { l.classList.toggle("is-selected", l.contains(r)); });
        renderCheckout();
      });
    });
  }
  function titleCase(s) { return String(s).toLowerCase().replace(/(^|\s)\S/g, function (m) { return m.toUpperCase(); }); }
  function quoteShipping(force) {
    var form = $("[data-checkout-form]");
    if (!form) return;
    var dep = form.elements.departamento.value, city = form.elements.ciudad.value.trim(), lines = validLines();
    if (ship.mode === "fijo" || !lines.length) return;
    if (!dep || city.length < 2) {
      if (ship.key !== "" || ship.options.length) {
        ship.options = []; ship.selected = ""; ship.key = "";
        shipBox('<p class="ship__hint">Elige el departamento y escribe la ciudad para ver las transportadoras y precios.</p>');
        renderCheckout();
      }
      return;
    }
    var key = shipKey(dep, city, lines);
    if (!force && key === ship.key) return;
    ship.key = key;
    var prev = selectedShip(), mySeq = ++ship.seq;
    ship.loading = true; ship.options = []; ship.selected = "";
    shipBox('<p class="ship__loading"><span class="spinner" aria-hidden="true"></span>Buscando transportadoras y precios…</p>');
    renderCheckout();
    fetch(CFG.shippingUrl || "/api/cotizar-envio.php", {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ departamento: dep, ciudad: city, items: lines })
    }).then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (res) {
        if (mySeq !== ship.seq) return;
        ship.loading = false;
        var d = res.d || {};
        if (res.ok && d.disponible === false) {
          ship.mode = "fijo";
          var panel = $("[data-ship-panel]"); if (panel) panel.hidden = true;
          var n = $("[data-pay-num]"); if (n) n.textContent = "3";
          renderCheckout();
          return;
        }
        ship.mode = "envia";
        if (!res.ok) {
          // No se reintenta solo: el cliente cambia la ciudad o pulsa "Intentar de nuevo".
          shipBox('<p class="ship__msg is-error">' + esc(d.mensaje || "No pudimos cotizar el envío. Revisa la ciudad e intenta de nuevo.") + "</p>" +
            (d.error === "ciudad" ? "" : '<button type="button" class="link-btn ship__retry" data-ship-retry>Intentar de nuevo</button>'));
          bindRetry();
          if (d.error === "ciudad") form.elements.ciudad.classList.add("is-invalid");
          renderCheckout();
          return;
        }
        form.elements.ciudad.classList.remove("is-invalid");
        ship.options = d.opciones || [];
        // Conserva la transportadora que el cliente ya había elegido, si sigue disponible.
        var same = prev && ship.options.filter(function (o) { return o.transportadora === prev.transportadora && o.servicio === prev.servicio; })[0];
        ship.selected = same ? same.id : (ship.options[0] ? ship.options[0].id : "");
        renderShipOptions(d);
        renderCheckout();
      })
      .catch(function () {
        if (mySeq !== ship.seq) return;
        ship.loading = false;
        shipBox('<p class="ship__msg is-error">No pudimos conectar para cotizar el envío. Revisa tu conexión.</p><button type="button" class="link-btn ship__retry" data-ship-retry>Intentar de nuevo</button>');
        bindRetry();
        renderCheckout();
      });
  }
  function bindRetry() {
    var b = $("[data-ship-retry]");
    if (b) b.addEventListener("click", function () { quoteShipping(true); });
  }
  function scheduleQuote(delay) {
    clearTimeout(ship.timer);
    ship.timer = setTimeout(function () { quoteShipping(false); }, delay == null ? 600 : delay);
  }

  function renderCheckout() {
    var lines = validLines();
    var empty = $("[data-checkout-empty]"), grid = $("[data-checkout-grid]");
    empty.hidden = lines.length > 0;
    grid.hidden = lines.length === 0;
    if (!lines.length) return;
    var box = $("[data-summary-items]");
    box.innerHTML = linesHTML(lines, true);
    bindLines(box);
    var t = totals(lines);
    $("[data-cart-subtotal]").textContent = money(t.subtotal);
    $("[data-cart-shipping]").textContent = t.pendiente ? (ship.loading ? "Cotizando…" : "Por elegir") : (t.porConfirmar ? "Por confirmar" : (t.envio === 0 ? "Gratis" : money(t.envio)));
    $("[data-cart-total]").textContent = money(t.total);
    var note = $("[data-shipping-note]");
    var noteTxt = t.porConfirmar ? t.texto : (t.pendiente && !ship.loading ? "Elige el departamento y la ciudad para calcular el envío." : "");
    note.textContent = noteTxt;
    note.hidden = !noteTxt;
    if (ship.mode !== "fijo") scheduleQuote(0);
  }
  function showError(msg) { var e = $("[data-checkout-error]"); e.textContent = msg; e.hidden = false; }

  async function pay(e) {
    if (e) e.preventDefault();
    var form = $("[data-checkout-form]"), btn = $("[data-pay]"), err = $("[data-checkout-error]");
    err.hidden = true;
    $$(".is-invalid", form).forEach(function (el) { el.classList.remove("is-invalid"); });
    if (!form.reportValidity()) return;
    var lines = validLines();
    if (!lines.length) { renderCheckout(); return; }
    var fd = new FormData(form), cliente = {};
    ["nombre", "email", "telefono", "documento", "departamento", "ciudad", "barrio", "direccion", "notas", "website"].forEach(function (k) { cliente[k] = (fd.get(k) || "").toString().trim(); });
    try { sessionStorage.setItem("cafe24_datos", JSON.stringify({ nombre: cliente.nombre, email: cliente.email, telefono: cliente.telefono, departamento: cliente.departamento, ciudad: cliente.ciudad, barrio: cliente.barrio, direccion: cliente.direccion })); } catch (x) {}
    if (ship.mode === "envia" && !selectedShip()) {
      showError(ship.loading ? "Espera un momento: estamos calculando el envío." : "Elige cómo quieres recibir tu pedido en la sección Envío.");
      var sp = $("[data-ship-panel]"); if (sp) sp.scrollIntoView({ behavior: "smooth", block: "center" });
      return;
    }

    btn.disabled = true; btn.textContent = "Conectando con Mercado Pago…";
    try {
      var r = await fetch(CFG.checkoutUrl || "/api/crear-pago.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ items: lines, cliente: cliente, website: cliente.website, envio_opcion: ship.selected || "" })
      });
      var data = await r.json().catch(function () { return {}; });
      if (r.ok && data.init_point) { window.location.href = data.init_point; return; }
      if (data.error === "datos" && data.campos) {
        data.campos.forEach(function (c) { var el = form.elements[c]; if (el) el.classList.add("is-invalid"); });
        showError("Revisa estos datos: " + data.campos.map(function (c) { return FIELD_LABELS[c] || c; }).join(", ") + ".");
      } else if (data.error === "vista_previa") {
        showError(data.mensaje);
      } else if (data.error === "envio") {
        showError(data.mensaje || "Elige de nuevo la opción de envío.");
        quoteShipping(true);
      } else if (data.error === "carrito") {
        showError("Algunos productos de tu carrito cambiaron. Revisa el resumen e intenta de nuevo.");
      } else {
        showError(data.error || "No pudimos iniciar el pago. Intenta de nuevo o escríbenos.");
      }
    } catch (x) {
      showError("No pudimos conectar con el servidor. Revisa tu conexión e intenta de nuevo.");
    }
    btn.disabled = false; btn.textContent = "Pagar con Mercado Pago";
  }
  function prefill() {
    try {
      var d = JSON.parse(sessionStorage.getItem("cafe24_datos") || "null"); if (!d) return;
      var form = $("[data-checkout-form]");
      Object.keys(d).forEach(function (k) { if (form.elements[k] && !form.elements[k].value) form.elements[k].value = d[k]; });
    } catch (e) {}
  }

  /* ---------- inicio ---------- */
  function render() {
    if (PAGE === "checkout") renderCheckout(); else renderDrawer();
  }

  function initTestBanner() {
    if (!/^prueba\./i.test(location.hostname)) return;
    var meta = document.createElement("meta"); meta.name = "robots"; meta.content = "noindex, nofollow";
    document.head.appendChild(meta);
    var bar = document.createElement("div");
    bar.className = "test-banner";
    bar.textContent = "Sitio de prueba · Los cambios aquí no son visibles para los clientes · Los pagos son de prueba";
    document.body.insertBefore(bar, document.body.firstChild);
    document.title = "[PRUEBA] " + document.title;
  }

  async function init() {
    safe("aviso de prueba", initTestBanner);
    safe("contacto", setupContactLinks);
    safe("menú", setupMenu);
    safe("animaciones", function () { initReveal(document); });
    if (PAGE === "checkout") {
      var cf = $("[data-checkout-form]");
      cf.addEventListener("submit", pay);
      prefill();
      cf.elements.departamento.addEventListener("change", function () { scheduleQuote(0); });
      cf.elements.ciudad.addEventListener("input", function () { scheduleQuote(900); });
      cf.elements.ciudad.addEventListener("change", function () { scheduleQuote(0); });
      if (/pedido=fallido/.test(location.search)) toast("Tu pago no se completó. Puedes intentarlo de nuevo.");
    } else {
      $$("[data-open-cart]").forEach(function (b) { b.addEventListener("click", openCart); });
      bindClose(document);
      document.addEventListener("keydown", function (e) { var d = $("[data-drawer]"); if (e.key === "Escape" && d && !d.hidden) closeCart(); });
      var go = $("[data-go-checkout]");
      if (go) go.addEventListener("click", function (e) { if (!validLines().length) e.preventDefault(); });
    }

    var notice = $("[data-catalog-notice]");
    try {
      await loadCatalog();
      if (notice && state.catalog.vista_previa && state.catalog.aviso_vista_previa) { notice.textContent = state.catalog.aviso_vista_previa; notice.hidden = false; }
    } catch (e) {
      if (notice) { notice.textContent = "No pudimos cargar los productos. Recarga la página o escríbenos."; notice.hidden = false; }
    }
    if (PAGE !== "checkout") { safe("filtros", renderFilters); safe("productos", renderProducts); }
    safe("carrito", render);
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
})();
