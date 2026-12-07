/* Café 24 – tienda online
   Catálogo y pago: Hostinger Ecommerce (Storefront API v2, canal personalizado).
   El carrito vive en el navegador (solo variant_id + cantidad) y el pago se hace
   en el checkout seguro de Hostinger. */
(function () {
  "use strict";

  var CFG = window.CAFE24_CONFIG || {};
  var API = (CFG.apiBase || "https://api-ecommerce.hostinger.com/v2") + "/channels/" + CFG.salesChannelId;
  var CART_KEY = "cafe24_cart_v1";

  var state = {
    products: [],          // productos normalizados
    variantsById: {},      // variant_id -> { variant, product }
    filter: "all",
    demo: false
  };

  /* ---------- utilidades ---------- */
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function stripHtml(html) {
    var d = document.createElement("div"); d.innerHTML = html || ""; return (d.textContent || "").trim();
  }
  function money(minor, currency) {
    var digits = currency && typeof currency.decimal_digits === "number" ? currency.decimal_digits : 0;
    var code = (currency && currency.code) || "COP";
    var value = minor / Math.pow(10, digits);
    try {
      return new Intl.NumberFormat("es-CO", { style: "currency", currency: code.toUpperCase(), minimumFractionDigits: 0, maximumFractionDigits: digits }).format(value);
    } catch (e) {
      return "$" + Math.round(value).toLocaleString("es-CO");
    }
  }
  function pickPrice(variant) {
    var prices = (variant && variant.prices) || [];
    if (!prices.length) return null;
    var p = prices.filter(function (x) { return (x.currency_code || "").toLowerCase() === "cop"; })[0] || prices[0];
    var amount = p.sale_amount != null ? p.sale_amount : p.amount;
    return { amount: amount, list: p.amount, onSale: p.sale_amount != null && p.sale_amount < p.amount, currency: p.currency || { code: p.currency_code || "COP", decimal_digits: 0 } };
  }
  function toast(msg) {
    var t = $("[data-toast]"); if (!t) return;
    t.textContent = msg; t.hidden = false; t.classList.add("is-in");
    clearTimeout(toast._t); toast._t = setTimeout(function () { t.classList.remove("is-in"); setTimeout(function () { t.hidden = true; }, 250); }, 2400);
  }
  async function getJSON(url) {
    var r = await fetch(url, { headers: { Accept: "application/json" } });
    if (!r.ok) throw new Error("HTTP " + r.status);
    return r.json();
  }

  /* ---------- WhatsApp / contacto ---------- */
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

  /* ---------- menú móvil ---------- */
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
  function isSizeOption(title) { return /presenta|peso|tama|gramo|size|cantidad/i.test(title || ""); }

  function normalize(product, variants) {
    var options = (product.options || []).map(function (o) {
      var values = [];
      (o.values || []).forEach(function (v) { if (v.value && values.indexOf(v.value) === -1) values.push(v.value); });
      return { id: o.id, title: o.title || "Opción", values: values, isSize: isSizeOption(o.title) };
    });
    var vs = variants.map(function (v) {
      var map = {};
      (v.options || []).forEach(function (o) { map[o.option_id] = o.value; });
      return { id: v.id, title: v.title, sku: v.sku, image: v.image_url, available: v.is_available !== false, preselected: v.is_preselected, opts: map, price: pickPrice(v) };
    });
    var img = product.thumbnail || (product.images && product.images[0] && product.images[0].url) || "";
    var collections = (product.product_collections || []).map(function (c) { return c && (c.title || c.name); }).filter(Boolean);
    return {
      id: product.id,
      title: product.title || "",
      subtitle: product.subtitle || stripHtml(product.description).slice(0, 140),
      ribbon: product.ribbon_text || "",
      image: img,
      available: product.is_available !== false,
      collections: collections,
      options: options,
      variants: vs
    };
  }

  async function loadCatalog() {
    var list = await getJSON(API + "/products?limit=100&sort_by=order");
    var products = list.data || [];
    if (!products.length) return [];
    var ids = products.map(function (p) { return p.id; });
    var variants = [];
    for (var i = 0; i < ids.length; i += 20) {
      var chunk = ids.slice(i, i + 20).join(",");
      var offset = 0, page;
      do {
        page = await getJSON(API + "/variants?limit=100&offset=" + offset + "&product_ids=" + encodeURIComponent(chunk));
        variants = variants.concat(page.data || []);
        offset += 100;
      } while ((page.data || []).length === 100);
    }
    return products.map(function (p) {
      return normalize(p, variants.filter(function (v) { return v.product_id === p.id; }));
    });
  }

  function demoCatalog() {
    var grind = ["Grano entero", "Para greca", "Filtro / goteo", "Prensa francesa", "Espresso", "Moka (italiana)"];
    var cur = { code: "COP", decimal_digits: 0 };
    function mk(id, title, sub, ribbon, img, coll, prices) {
      var options = [{ id: id + "_p", title: "Presentación", values: Object.keys(prices), isSize: true }, { id: id + "_m", title: "Molienda", values: grind, isSize: false }];
      var variants = [];
      Object.keys(prices).forEach(function (size) {
        grind.forEach(function (g) {
          var o = {}; o[id + "_p"] = size; o[id + "_m"] = g;
          variants.push({ id: "demo_" + id + "_" + size + "_" + g, title: size + " / " + g, opts: o, available: true, price: { amount: prices[size], currency: cur } });
        });
      });
      return { id: id, title: title, subtitle: sub, ribbon: ribbon, image: img, available: true, collections: coll, options: options, variants: variants, demo: true };
    }
    return [
      mk("origen", "Café 24 Origen", "Notas de chocolate, panela y caramelo · Lo molemos a tu medida", "Más vendido", "assets/img/demo-origen.jpg", ["Café"], { "340 g": 38000, "500 g": 52000 }),
      mk("clasico", "Café 24 Molido Clásico", "Notas de cacao y nuez · Ideal para greca o filtro", "", "assets/img/demo-molido.jpg", ["Café"], { "340 g": 36000, "500 g": 49000 }),
      mk("reserva", "Café 24 Reserva", "Notas de frutos rojos y miel · Edición limitada", "Edición especial", "assets/img/demo-reserva.jpg", ["Café"], { "500 g": 58000 }),
      mk("kit", "Kit Regalo Café 24", "Café 250 g + taza de cerámica + filtro para método", "Ideal para regalar", "assets/img/demo-kit.jpg", ["Regalos"], { "Kit": 95000 })
    ];
  }

  function indexVariants() {
    state.variantsById = {};
    state.products.forEach(function (p) { p.variants.forEach(function (v) { state.variantsById[v.id] = { variant: v, product: p }; }); });
  }

  function defaultSelection(p) {
    var v = p.variants.filter(function (x) { return x.preselected && x.available; })[0] || p.variants.filter(function (x) { return x.available; })[0] || p.variants[0];
    var sel = {};
    p.options.forEach(function (o) { sel[o.id] = v && v.opts[o.id] != null ? v.opts[o.id] : o.values[0]; });
    return sel;
  }
  function findVariant(p, sel) {
    if (!p.options.length) return p.variants[0];
    return p.variants.filter(function (v) {
      return p.options.every(function (o) { return v.opts[o.id] === sel[o.id]; });
    })[0] || null;
  }

  /* ---------- render ---------- */
  function renderFilters() {
    var box = $("[data-filters]"); if (!box) return;
    var cols = [];
    state.products.forEach(function (p) { p.collections.forEach(function (c) { if (cols.indexOf(c) === -1) cols.push(c); }); });
    if (cols.length < 2) { box.innerHTML = ""; return; }
    var all = [{ k: "all", t: "Todos" }].concat(cols.map(function (c) { return { k: c, t: c }; }));
    box.innerHTML = all.map(function (f) {
      return '<button type="button" role="tab" class="chip-filter' + (state.filter === f.k ? " is-active" : "") + '" aria-selected="' + (state.filter === f.k) + '" data-filter="' + esc(f.k) + '">' + esc(f.t) + "</button>";
    }).join("");
    $$("[data-filter]", box).forEach(function (b) {
      b.addEventListener("click", function () { state.filter = b.getAttribute("data-filter"); renderFilters(); renderProducts(); });
    });
  }

  function cardHTML(p) {
    var sel = defaultSelection(p);
    var opts = p.options.map(function (o) {
      if (o.values.length <= 1) return "";
      if (o.isSize) {
        return '<div class="card__sizes" role="radiogroup" aria-label="' + esc(o.title) + '">' + o.values.map(function (val) {
          return '<button type="button" class="size-chip' + (sel[o.id] === val ? " is-active" : "") + '" role="radio" aria-checked="' + (sel[o.id] === val) + '" data-opt="' + esc(o.id) + '" data-val="' + esc(val) + '">' + esc(val) + "</button>";
        }).join("") + "</div>";
      }
      var sid = "sel_" + p.id + "_" + o.id;
      return '<label class="field" for="' + esc(sid) + '"><span class="field__label">' + esc(o.title) + '</span><span class="field__control"><select id="' + esc(sid) + '" data-opt="' + esc(o.id) + '">' +
        o.values.map(function (val) { return '<option' + (sel[o.id] === val ? " selected" : "") + ">" + esc(val) + "</option>"; }).join("") +
        '</select><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span></label>';
    }).join("");
    var img = p.image
      ? '<img src="' + esc(p.image) + '" alt="' + esc(p.title) + '" loading="lazy" onerror="this.parentNode.classList.add(\'is-empty\'); this.remove();">'
      : "";
    return '<article class="card" data-product="' + esc(p.id) + '">' +
      '<div class="card__media' + (p.image ? "" : " is-empty") + '">' + img + '<img class="card__placeholder" src="assets/img/emblema.svg" alt="" aria-hidden="true">' +
      (p.ribbon ? '<span class="ribbon">' + esc(p.ribbon) + "</span>" : "") + "</div>" +
      '<div class="card__body"><h3>' + esc(p.title) + "</h3>" +
      (p.subtitle ? '<p class="card__desc">' + esc(p.subtitle) + "</p>" : "") +
      opts +
      '<div class="card__buy"><div class="card__price"><strong data-price></strong><small data-unit></small></div>' +
      '<button type="button" class="btn btn--primary btn--sm" data-add><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>Agregar</button></div>' +
      "</div></article>";
  }

  function updateCard(card, p) {
    var sel = {};
    $$("[data-opt]", card).forEach(function (el) {
      if (el.tagName === "SELECT") sel[el.getAttribute("data-opt")] = el.value;
      else if (el.classList.contains("is-active")) sel[el.getAttribute("data-opt")] = el.getAttribute("data-val");
    });
    p.options.forEach(function (o) { if (sel[o.id] == null) sel[o.id] = o.values[0]; });
    var v = findVariant(p, sel);
    var priceEl = $("[data-price]", card), unitEl = $("[data-unit]", card), add = $("[data-add]", card);
    if (v && v.price) {
      priceEl.innerHTML = money(v.price.amount, v.price.currency) + (v.price.onSale ? ' <s>' + money(v.price.list, v.price.currency) + "</s>" : "");
      var size = p.options.filter(function (o) { return o.isSize; }).map(function (o) { return sel[o.id]; })[0];
      unitEl.textContent = "COP" + (size ? " · " + size : "");
    } else {
      priceEl.textContent = "—"; unitEl.textContent = "";
    }
    var ok = !!(v && v.available && p.available);
    add.disabled = !ok;
    add.lastChild.textContent = ok ? "Agregar" : "Agotado";
    card._variant = v;
  }

  function renderProducts() {
    var grid = $("[data-products]"); if (!grid) return;
    var items = state.products.filter(function (p) { return state.filter === "all" || p.collections.indexOf(state.filter) !== -1; });
    grid.innerHTML = items.map(cardHTML).join("");
    $$(".card", grid).forEach(function (card) {
      var p = state.products.filter(function (x) { return x.id === card.getAttribute("data-product"); })[0];
      updateCard(card, p);
      $$(".size-chip", card).forEach(function (chip) {
        chip.addEventListener("click", function () {
          $$('.size-chip[data-opt="' + chip.getAttribute("data-opt") + '"]', card).forEach(function (c) { c.classList.remove("is-active"); c.setAttribute("aria-checked", "false"); });
          chip.classList.add("is-active"); chip.setAttribute("aria-checked", "true");
          updateCard(card, p);
        });
      });
      $$("select", card).forEach(function (s) { s.addEventListener("change", function () { updateCard(card, p); }); });
      $("[data-add]", card).addEventListener("click", function () {
        if (!card._variant) return;
        addToCart(card._variant.id, 1);
        toast(p.title + " agregado al carrito");
      });
    });
  }

  /* ---------- carrito ---------- */
  function readCart() {
    try { var c = JSON.parse(localStorage.getItem(CART_KEY) || "[]"); return Array.isArray(c) ? c : []; } catch (e) { return []; }
  }
  function writeCart(c) {
    try { localStorage.setItem(CART_KEY, JSON.stringify(c)); } catch (e) { /* almacenamiento no disponible */ }
    renderCart();
  }
  function addToCart(variantId, qty) {
    var c = readCart();
    var line = c.filter(function (l) { return l.variant_id === variantId; })[0];
    if (line) line.quantity = Math.min(99, line.quantity + qty); else c.push({ variant_id: variantId, quantity: qty });
    writeCart(c);
  }
  function setQty(variantId, qty) {
    var c = readCart().map(function (l) { if (l.variant_id === variantId) l.quantity = qty; return l; }).filter(function (l) { return l.quantity > 0; });
    writeCart(c);
  }

  function renderCart() {
    var c = readCart().filter(function (l) { return state.variantsById[l.variant_id] || !state.products.length; });
    var count = c.reduce(function (n, l) { return n + l.quantity; }, 0);
    $$("[data-cart-count]").forEach(function (el) { el.textContent = count; el.classList.toggle("is-empty", count === 0); });
    var body = $("[data-cart-items]"); if (!body) return;
    if (!c.length) {
      body.innerHTML = '<div class="cart-empty"><img src="assets/img/emblema.svg" alt="" width="72" height="72"><p>Tu carrito está vacío.</p><a class="btn btn--outline btn--sm" href="#tienda" data-close-cart>Ver cafés</a></div>';
      $("[data-cart-total]").textContent = money(0, { code: "COP", decimal_digits: 0 });
      $("[data-checkout]").disabled = true;
      bindClose(body);
      return;
    }
    var total = 0, cur = null;
    body.innerHTML = c.map(function (l) {
      var ref = state.variantsById[l.variant_id];
      if (!ref) return "";
      var v = ref.variant, p = ref.product;
      if (v.price) { total += v.price.amount * l.quantity; cur = v.price.currency; }
      var img = v.image || p.image;
      return '<div class="line">' +
        '<div class="line__img">' + (img ? '<img src="' + esc(img) + '" alt="" loading="lazy">' : '<img src="assets/img/emblema.svg" alt="">') + "</div>" +
        '<div class="line__info"><strong>' + esc(p.title) + "</strong><small>" + esc(v.title || "") + "</small>" +
        '<div class="qty"><button type="button" aria-label="Quitar uno" data-qty="' + esc(v.id) + '" data-d="-1">−</button><span>' + l.quantity + '</span><button type="button" aria-label="Agregar uno" data-qty="' + esc(v.id) + '" data-d="1">+</button></div></div>' +
        '<div class="line__right"><strong>' + (v.price ? money(v.price.amount * l.quantity, v.price.currency) : "—") + '</strong><button type="button" class="link-btn" data-remove="' + esc(v.id) + '">Quitar</button></div>' +
        "</div>";
    }).join("");
    $("[data-cart-total]").textContent = money(total, cur || { code: "COP", decimal_digits: 0 });
    $("[data-checkout]").disabled = false;
    $$("[data-qty]", body).forEach(function (b) {
      b.addEventListener("click", function () {
        var id = b.getAttribute("data-qty");
        var line = readCart().filter(function (l) { return l.variant_id === id; })[0];
        if (line) setQty(id, Math.min(99, line.quantity + parseInt(b.getAttribute("data-d"), 10)));
      });
    });
    $$("[data-remove]", body).forEach(function (b) { b.addEventListener("click", function () { setQty(b.getAttribute("data-remove"), 0); }); });
  }

  function openCart() {
    var d = $("[data-drawer]"); d.hidden = false;
    requestAnimationFrame(function () { d.classList.add("is-open"); });
    document.body.classList.add("no-scroll");
    var close = $(".drawer__head [data-close-cart]"); if (close) close.focus();
  }
  function closeCart() {
    var d = $("[data-drawer]"); d.classList.remove("is-open");
    document.body.classList.remove("no-scroll");
    setTimeout(function () { d.hidden = true; }, 250);
  }
  function bindClose(root) { $$("[data-close-cart]", root).forEach(function (b) { b.addEventListener("click", closeCart); }); }

  async function checkout() {
    var err = $("[data-checkout-error]"), btn = $("[data-checkout]");
    err.hidden = true;
    var items = readCart().filter(function (l) { return state.variantsById[l.variant_id]; }).map(function (l) { return { variant_id: l.variant_id, quantity: l.quantity }; });
    if (!items.length) return;
    if (state.demo) {
      err.textContent = "Vista previa: los pagos se activarán cuando carguemos los productos reales en la tienda.";
      err.hidden = false; return;
    }
    btn.disabled = true; btn.textContent = "Preparando pago…";
    try {
      var origin = window.location.origin;
      var r = await fetch(API + "/checkout", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ items: items, success_url: origin + "/gracias/", cancel_url: origin + "/?pedido=cancelado#tienda", locale: CFG.locale || "es-CO" })
      });
      var data = await r.json().catch(function () { return {}; });
      if (!r.ok || !data.url) throw new Error(data.message || ("HTTP " + r.status));
      window.location.href = data.url;
    } catch (e) {
      err.textContent = "No pudimos iniciar el pago. Intenta de nuevo o escríbenos.";
      err.hidden = false;
      btn.disabled = false; btn.textContent = "Finalizar compra";
      if (window.console) console.error("Checkout:", e);
    }
  }

  /* ---------- inicio ---------- */
  async function init() {
    setupContactLinks();
    setupMenu();
    $$("[data-open-cart]").forEach(function (b) { b.addEventListener("click", openCart); });
    bindClose(document);
    document.addEventListener("keydown", function (e) { if (e.key === "Escape" && !$("[data-drawer]").hidden) closeCart(); });
    $("[data-checkout]").addEventListener("click", checkout);
    if (/pedido=cancelado/.test(location.search)) toast("Tu pago no se completó. Tu carrito sigue guardado.");

    var notice = $("[data-catalog-notice]");
    try {
      state.products = await loadCatalog();
    } catch (e) {
      state.products = [];
      if (window.console) console.warn("Catálogo no disponible:", e);
    }
    if (!state.products.length && CFG.showDemoWhenEmpty) {
      state.products = demoCatalog(); state.demo = true;
      notice.textContent = "Vista previa con productos de ejemplo. Muy pronto podrás comprar aquí.";
      notice.hidden = false;
    } else if (!state.products.length) {
      notice.textContent = "Estamos preparando nuestro catálogo. Escríbenos y te ayudamos con tu pedido.";
      notice.hidden = false;
    }
    indexVariants();
    renderFilters();
    renderProducts();
    renderCart();
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
})();
