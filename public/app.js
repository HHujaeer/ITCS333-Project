// PROVIDED — shared frontend shell with graceful-degradation helper.
// Each module's page lives under public/<module>/; this is the shared shell.

'use strict';

// How this file is organised:
//   1. Helpers      - showBanner, apiFetch, api, escapeHtml
//   2. Navigation   - renderNav, showView
//   3. One section per page: Products, Cart, Orders, Auth, Admin
//   4. Start-up     - checks if someone is logged in, then shows products

let currentUser = null;   // null till users logs in, then it's {id, username, is_admin}
let productsById = {};
let categories = [];


/* ---------------------------------------------------------------------
   1. HELPERS
   --------------------------------------------------------------------- */

// Graceful degradation: show an inline banner when a dependency endpoint errors
// (e.g., a module returns MODULE_UNAVAILABLE / 503). Never let the page crash.
function showBanner(message) {
  const banner = document.getElementById('error-banner');
  if (!banner) return;
  document.getElementById('error-text').textContent = message;
  banner.style.display = 'block';
}

function hideBanner() {
  const banner = document.getElementById('error-banner');
  if (banner) banner.style.display = 'none';
}

// Fetch wrapper that degrades gracefully on 503/network errors.
async function apiFetch(path, options) {
  try {
    const res = await fetch(path, options);
    if (res.status === 503) {
      showBanner('A service is temporarily unavailable (503). Some features may not work.');
      return null;
    }
    return res;
  } catch (e) {
    showBanner('A service is unreachable. Some features may not work.');
    return null;
  }
}

// Called as such: api("POST", "/cart", {product_id: 1, qty: 2})
// Returns { ok, status, data } or null if the endpoint gives nothing back
async function api(method, path, body) {
  const options = { method: method, headers: {} };
  if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }
  const res = await apiFetch('/api' + path, options);
  if (!res) return null;
  let data = null;
  try {
    data = await res.json();
  } catch (e) {
    // resp wasn't json
    showBanner('The server sent an unexpected response (' + res.status + '). Some features may not work.');
    return null;
  }
  return { ok: res.ok, status: res.status, data: data };
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));
}

function money(n) {
  return '$' + Number(n).toFixed(2);
}


/* ---------------------------------------------------------------------
   2. NAVIGATION
   --------------------------------------------------------------------- */

function renderNav() {
  let links = `<li class="nav-item"><a class="nav-link" href="#" onclick="showView('products'); return false;">Products</a></li>`;

  if (currentUser) {
    links += `<li class="nav-item"><a class="nav-link" href="#" onclick="showView('cart'); return false;">Cart</a></li>`;
    links += `<li class="nav-item"><a class="nav-link" href="#" onclick="showView('orders'); return false;">Orders</a></li>`;
    if (Number(currentUser.is_admin) === 1) {
      links += `<li class="nav-item"><a class="nav-link" href="#" onclick="showView('admin'); return false;">Admin</a></li>`;
    }
    links += `<li class="nav-item"><span class="nav-link navbar-text">Hi, ${escapeHtml(currentUser.username)}</span></li>`;
    links += `<li class="nav-item"><a class="nav-link" href="#" onclick="logout(); return false;">Logout</a></li>`;
  } else {
    links += `<li class="nav-item"><a class="nav-link" href="#" onclick="showView('login'); return false;">Login</a></li>`;
  }
  document.getElementById('nav').innerHTML = links;
}

// SPA logic, the views are controlled by JS
function showView(name) {
  document.querySelectorAll('.view').forEach((v) => v.classList.add('d-none'));
  document.getElementById('view-' + name).classList.remove('d-none');

  if (name === 'products') loadProducts();
  if (name === 'cart') loadCart();
  if (name === 'orders') loadOrders();
  if (name === 'admin') loadAdmin();
}


/* ---------------------------------------------------------------------
   3a. PRODUCTS  (contract: catalog.md)
   --------------------------------------------------------------------- */

async function loadCategories() {
  const r = await api('GET', '/catalog/categories');
  if (!r || !r.ok) return;
  categories = r.data.data;

  const select = document.getElementById('category-filter');
  select.innerHTML = '<option value="">All categories</option>' +
    categories.map((c) => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
}

async function loadProducts() {
  // constructs URL with search and filters
  const params = new URLSearchParams();
  const q = document.getElementById('search').value.trim();
  const cat = document.getElementById('category-filter').value;
  if (q) params.set('q', q);
  if (cat) params.set('category_id', cat);

  const r = await api('GET', '/catalog/products?' + params.toString());
  if (!r || !r.ok) return;

  r.data.data.forEach((p) => { productsById[p.id] = p; });

  const list = document.getElementById('product-list');
  if (r.data.data.length === 0) {
    list.innerHTML = '<p class="text-muted">No products found.</p>';
    return;
  }

  // One Bootstrap card per product
  list.innerHTML = r.data.data.map((p) => `
    <div class="col-sm-6 col-lg-4">
      <div class="card h-100 shadow-sm">
        <div class="card-body d-flex flex-column">
          <h5 class="card-title">${escapeHtml(p.name)}</h5>
          <p class="card-text fs-5 mb-1">${money(p.price)}</p>
          <p class="text-muted small">${p.stock > 0 ? p.stock + ' in stock' : 'Out of stock'}</p>
          <button class="btn btn-primary mt-auto" ${p.stock > 0 ? '' : 'disabled'}
                  onclick="addToCart(${p.id})">Add to cart</button>
        </div>
      </div>
    </div>`).join('');
}


/* ---------------------------------------------------------------------
   3b. CART  (contract: cart.md)
   --------------------------------------------------------------------- */

async function addToCart(productId) {
  const r = await api('POST', '/cart', { product_id: productId, qty: 1 });
  if (!r) return;
  if (r.status === 401) {
    alert('Please log in first');
    showView('login');
  } else if (r.ok) {
    alert('Added to cart');
  } else {
    alert(r.data.error);
  }
}

async function loadCart() {
  const r = await api('GET', '/cart');
  if (!r) return;
  const box = document.getElementById('cart-content');
  if (!r.ok) { box.innerHTML = ''; alert(r.data.error); return; }

  if (r.data.data.length === 0) {
    box.innerHTML = '<p class="text-muted">Your cart is empty.</p>';
    return;
  }

  // cart gives product_id, we still need the name
  const rows = r.data.data.map((line) => {
    const p = productsById[line.product_id];
    const name = p ? p.name : 'Product #' + line.product_id;
    return `
      <tr>
        <td>${escapeHtml(name)}</td>
        <td>${money(line.unit_price)}</td>
        <td style="width:100px">
          <input type="number" min="1" class="form-control form-control-sm"
                 id="qty-${line.id}" value="${line.qty}">
        </td>
        <td>${money(line.subtotal)}</td>
        <td class="text-end">
          <button class="btn btn-sm btn-outline-primary" onclick="updateCart(${line.id})">Update</button>
          <button class="btn btn-sm btn-outline-danger" onclick="removeFromCart(${line.id})">Remove</button>
        </td>
      </tr>`;
  }).join('');

  box.innerHTML = `
    <table class="table bg-white align-middle">
      <thead><tr><th>Product</th><th>Price</th><th>Qty</th><th>Subtotal</th><th></th></tr></thead>
      <tbody>${rows}</tbody>
      <tfoot><tr><th colspan="3">Total</th><th>${money(r.data.total)}</th><th></th></tr></tfoot>
    </table>
    <button class="btn btn-success" onclick="checkout()">Checkout</button>`;
}

async function updateCart(lineId) {
  const qty = Number(document.getElementById('qty-' + lineId).value);
  const r = await api('PATCH', '/cart/' + lineId, { qty: qty });
  if (r && r.ok) loadCart(); else if (r) alert(r.data.error);
}

async function removeFromCart(lineId) {
  const r = await api('DELETE', '/cart/' + lineId);
  if (r && r.ok) loadCart(); else if (r) alert(r.data.error);
}


/* ---------------------------------------------------------------------
   3c. ORDERS  (contract: orders.md)
   --------------------------------------------------------------------- */

async function checkout() {
  const r = await api('POST', '/orders');
  if (!r) return;
  if (r.ok) {
    alert('Order placed!');
    showView('orders');
  } else {
    alert(r.data.error);
  }
}

async function loadOrders() {
  document.getElementById('order-details').innerHTML = '';
  const r = await api('GET', '/orders');
  if (!r) return;
  const box = document.getElementById('orders-content');
  if (!r.ok) { box.innerHTML = ''; alert(r.data.error); return; }

  if (r.data.data.length === 0) {
    box.innerHTML = '<p class="text-muted">No orders yet.</p>';
    return;
  }

  const rows = r.data.data.map((o) => `
    <tr>
      <td>#${o.id}</td>
      <td>${escapeHtml(o.created_at)}</td>
      <td>${money(o.total)}</td>
      <td class="text-end">
        <button class="btn btn-sm btn-outline-primary" onclick="showOrder(${o.id})">Details</button>
      </td>
    </tr>`).join('');

  box.innerHTML = `
    <table class="table bg-white align-middle">
      <thead><tr><th>Order</th><th>Date</th><th>Total</th><th></th></tr></thead>
      <tbody>${rows}</tbody>
    </table>`;
}

async function showOrder(id) {
  const r = await api('GET', '/orders/' + id);
  if (!r) return;
  if (!r.ok) { alert(r.data.error); return; }

  const items = r.data.items.map((i) => {
    const p = productsById[i.product_id];
    const name = p ? p.name : 'Product #' + i.product_id;
    return `<li class="list-group-item d-flex justify-content-between">
              <span>${escapeHtml(name)} &times; ${i.qty}</span>
              <span>${money(i.unit_price * i.qty)}</span>
            </li>`;
  }).join('');

  document.getElementById('order-details').innerHTML = `
    <div class="card">
      <div class="card-header">Order #${r.data.id}</div>
      <ul class="list-group list-group-flush">${items}</ul>
    </div>`;
}


/* ---------------------------------------------------------------------
   3d. AUTH  (contract: auth.md)
   --------------------------------------------------------------------- */

async function login() {
  const r = await api('POST', '/auth/login', {
    username: document.getElementById('login-username').value.trim(),
    password: document.getElementById('login-password').value
  });
  if (!r) return;
  if (r.ok) {
    currentUser = r.data;
    renderNav();
    showView('products');
  } else {
    alert(r.data.error);
  }
}

async function register() {
  const r = await api('POST', '/auth/register', {
    username: document.getElementById('reg-username').value.trim(),
    password: document.getElementById('reg-password').value
  });
  if (!r) return;
  if (r.ok) alert('Account created. You can log in now.');
  else alert(r.data.error);
}

async function logout() {
  await api('POST', '/auth/logout');
  currentUser = null;
  renderNav();
  showView('products');
}


/* ---------------------------------------------------------------------
   3e. ADMIN  (contract: admin.md)
   --------------------------------------------------------------------- */

async function loadAdmin() {
  // category dropdown for admin form
  document.getElementById('admin-category').innerHTML =
    categories.map((c) => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');

  const r = await api('GET', '/catalog/products');
  if (r && r.ok) {
    r.data.data.forEach((p) => { productsById[p.id] = p; });
    const rows = r.data.data.map((p) => `
      <tr>
        <td>${p.id}</td>
        <td>${escapeHtml(p.name)}</td>
        <td>${money(p.price)}</td>
        <td>${p.stock}</td>
        <td class="text-end">
          <button class="btn btn-sm btn-outline-primary" onclick="editProduct(${p.id})">Edit</button>
          <button class="btn btn-sm btn-outline-danger" onclick="deleteProduct(${p.id})">Delete</button>
        </td>
      </tr>`).join('');
    document.getElementById('admin-products').innerHTML = `
      <table class="table bg-white align-middle">
        <thead><tr><th>ID</th><th>Name</th><th>Price</th><th>Stock</th><th></th></tr></thead>
        <tbody>${rows}</tbody>
      </table>`;
  }

  const rep = await api('GET', '/admin/reports/sales');
  const box = document.getElementById('admin-report');
  if (rep && rep.ok) {
    const rows = rep.data.data.map((o) => `
      <tr><td>#${o.order_id}</td><td>${o.user_id}</td><td>${money(o.total)}</td><td>${escapeHtml(o.created_at)}</td></tr>`).join('');
    box.innerHTML = `
      <p class="fs-5">Revenue: <strong>${money(rep.data.revenue)}</strong></p>
      <table class="table bg-white">
        <thead><tr><th>Order</th><th>User</th><th>Total</th><th>Date</th></tr></thead>
        <tbody>${rows}</tbody>
      </table>`;
  } else if (rep) {
    box.innerHTML = '';
    alert(rep.data.error);
  }
}

function editProduct(id) {
  const p = productsById[id];
  document.getElementById('admin-form-title').textContent = 'Edit product #' + id;
  document.getElementById('admin-id').value = id;
  document.getElementById('admin-category').value = p.category_id;
  document.getElementById('admin-name').value = p.name;
  document.getElementById('admin-price').value = p.price;
  document.getElementById('admin-stock').value = p.stock;
  window.scrollTo(0, 0);
}

function resetAdminForm() {
  document.getElementById('admin-form-title').textContent = 'Add product';
  document.getElementById('admin-id').value = '';
  document.getElementById('admin-name').value = '';
  document.getElementById('admin-price').value = '';
  document.getElementById('admin-stock').value = '';
}

// POST if there's no id, PUT if there is one
async function saveProduct() {
  const id = document.getElementById('admin-id').value;
  const body = {
    category_id: Number(document.getElementById('admin-category').value),
    name: document.getElementById('admin-name').value.trim(),
    price: Number(document.getElementById('admin-price').value),
    stock: Number(document.getElementById('admin-stock').value)
  };
  const r = id ? await api('PUT', '/admin/products/' + id, body)
    : await api('POST', '/admin/products', body);
  if (!r) return;
  if (r.ok) {
    resetAdminForm();
    loadAdmin();
  } else {
    alert(r.data.error);
  }
}

async function deleteProduct(id) {
  if (!confirm('Delete this product?')) return;
  const r = await api('DELETE', '/admin/products/' + id);
  if (r && r.ok) loadAdmin();
  else if (r) alert(r.data.error);
}


/* ---------------------------------------------------------------------
   4. START-UP
   --------------------------------------------------------------------- */

async function start() {
  const me = await api('GET', '/auth/me');
  if (me && me.ok) currentUser = me.data;

  renderNav();
  await loadCategories();
  showView('products');
}

start();
