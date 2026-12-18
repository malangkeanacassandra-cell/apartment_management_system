(function (global) {
  const BASE = ((global.AppConfig && global.AppConfig.API_BASE_URL) || '../backend/api').replace(/\/$/, '');
  const TOKEN_KEY = 'amck_token';

  function getToken() {
    try { return global.localStorage.getItem(TOKEN_KEY) || ''; } catch (error) { return ''; }
  }

  function setToken(token) {
    try {
      if (token) global.localStorage.setItem(TOKEN_KEY, token);
      else global.localStorage.removeItem(TOKEN_KEY);
    } catch (error) { /* storage blocked: the login just will not persist */ }
  }

  // options: { query, form (FormData), public (do not send token) }
  async function request(method, endpoint, body, query, form) {
    const url = BASE + '/' + endpoint + '.php' + (query ? '?' + new URLSearchParams(query).toString() : '');
    const headers = { Accept: 'application/json' };
    const options = { method: method, headers: headers };

    const token = getToken();
    if (token) headers.Authorization = 'Bearer ' + token;

    if (form) {
      options.body = form; // the browser sets the multipart Content-Type
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }

    let response;
    try {
      response = await global.fetch(url, options);
    } catch (error) {
      throw new Error('Cannot reach the server. If the backend is on Render, it may be waking up (wait about a minute and try again).');
    }

    let data = null;
    try {
      data = await response.json();
    } catch (error) {
      data = null;
    }

    if (!response.ok) {
      if (response.status === 401 && endpoint !== 'auth' && token) {
        // The saved login expired (or the password was changed elsewhere).
        setToken('');
        global.location.reload();
      }
      const failure = new Error((data && data.error) || 'Request failed (' + response.status + ').');
      failure.status = response.status;
      throw failure;
    }
    return data || {};
  }

  function pad(n) { return String(n).padStart(2, '0'); }
  function toISO(date) { return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()); }
  function todayISO() { return toISO(new Date()); }
  function parseISO(iso) {
    const parts = String(iso).slice(0, 10).split('-').map(Number);
    return new Date(parts[0], parts[1] - 1, parts[2]);
  }

  /* ---------- auth ---------- */
  async function authStatus() {
    return request('GET', 'auth', undefined, { action: 'status' });
  }
  async function setup(email, password, confirm) {
    const data = await request('POST', 'auth', { email: email, password: password, confirm: confirm }, { action: 'setup' });
    setToken(data.token);
    return data;
  }
  async function login(password) {
    const data = await request('POST', 'auth', { password: password }, { action: 'login' });
    setToken(data.token);
    return data;
  }
  async function logout() {
    setToken('');
  }
  async function changePassword(currentPassword, newPassword, confirm) {
    const data = await request('POST', 'auth', { currentPassword: currentPassword, newPassword: newPassword, confirm: confirm }, { action: 'change-password' });
    if (data.token) setToken(data.token);
    return data;
  }
  async function requestEmailChange(password, newEmail) {
    return request('POST', 'auth', { password: password, newEmail: newEmail }, { action: 'request-email-change' });
  }
  async function confirmEmailChange(changeToken, code) {
    return request('POST', 'auth', { changeToken: changeToken, code: code }, { action: 'confirm-email-change' });
  }
  async function forgotPassword(email) {
    return request('POST', 'auth', { email: email }, { action: 'forgot-password' });
  }
  async function resetPassword(email, code, newPassword, confirm) {
    return request('POST', 'auth', { email: email, code: code, newPassword: newPassword, confirm: confirm }, { action: 'reset-password' });
  }

  /* ---------- units ---------- */
  async function getUnits() { return (await request('GET', 'units')).units; }
  async function getUnit(id) {
    try {
      return (await request('GET', 'units', undefined, { id: id })).unit;
    } catch (error) {
      if (error.status === 404) return null;
      throw error;
    }
  }
  async function addUnit(data) { return (await request('POST', 'units', data)).unit; }
  async function updateUnit(id, data) {
    return request('PUT', 'units', Object.assign({}, data, { id: id, action: 'details' }));
  }
  async function updateRent(id, data) {
    return request('PUT', 'units', Object.assign({}, data, { id: id, action: 'rent' }));
  }
  async function deleteUnits(ids) { return request('DELETE', 'units', { ids: ids }); }

  /* ---------- tenants ---------- */
  async function getTenants() { return (await request('GET', 'tenants')).tenants; }
  async function getTenant(id) {
    try {
      return (await request('GET', 'tenants', undefined, { id: id })).tenant;
    } catch (error) {
      if (error.status === 404) return null;
      throw error;
    }
  }
  async function addTenant(data) { return request('POST', 'tenants', data); }
  async function updateTenant(id, data) {
    return (await request('PUT', 'tenants', Object.assign({}, data, { id: id }))).tenant;
  }
  async function deleteTenant(id) { return request('DELETE', 'tenants', { id: id }); }
  async function deleteTenants(ids) { return request('DELETE', 'tenants', { ids: ids }); }
  async function getTenantHistory(unitId) {
    return (await request('GET', 'tenants', undefined, { history: '1', unitId: unitId })).history;
  }

  /* ---------- payments / dashboard ---------- */
  async function markPaid(unitId) { return request('POST', 'payments', { unitId: unitId }); }
  async function recordDeposit(unitId) { return request('POST', 'payments', { unitId: unitId, type: 'deposit' }); }
  async function getPayments(unitId) {
    return (await request('GET', 'payments', undefined, unitId ? { unitId: unitId } : undefined)).payments;
  }
  async function getDashboard(month) { return request('GET', 'dashboard', undefined, month ? { month: month } : undefined); }
  async function getStats() { return (await getDashboard()).stats; }

  /* ---------- pictures ---------- */
  function imageUrl(id) { return BASE + '/images.php?id=' + encodeURIComponent(id); }
  async function uploadImage(unitId, blob) {
    const form = new FormData();
    form.append('unitId', unitId);
    form.append('image', blob, 'unit.jpg');
    return (await request('POST', 'images', undefined, undefined, form)).image;
  }
  async function deleteImage(id) { return request('DELETE', 'images', undefined, { id: id }); }

  /* ---------- public pages (no login) ---------- */
  async function getPublicProfile(token) {
    return (await request('GET', 'public-profile', undefined, { token: token })).profile;
  }
  async function getPublicUnit(token) {
    return (await request('GET', 'public-unit', undefined, { token: token })).unit;
  }

  global.Api = {
    parseISO: parseISO,
    toISO: toISO,
    todayISO: todayISO,
    hasToken: function () { return Boolean(getToken()); },
    authStatus: authStatus,
    setup: setup,
    login: login,
    logout: logout,
    changePassword: changePassword,
    requestEmailChange: requestEmailChange,
    confirmEmailChange: confirmEmailChange,
    forgotPassword: forgotPassword,
    resetPassword: resetPassword,
    getUnits: getUnits,
    getUnit: getUnit,
    addUnit: addUnit,
    updateUnit: updateUnit,
    updateRent: updateRent,
    deleteUnits: deleteUnits,
    getTenants: getTenants,
    getTenant: getTenant,
    addTenant: addTenant,
    updateTenant: updateTenant,
    deleteTenant: deleteTenant,
    deleteTenants: deleteTenants,
    getTenantHistory: getTenantHistory,
    markPaid: markPaid,
    recordDeposit: recordDeposit,
    getPayments: getPayments,
    getDashboard: getDashboard,
    getStats: getStats,
    imageUrl: imageUrl,
    uploadImage: uploadImage,
    deleteImage: deleteImage,
    getPublicProfile: getPublicProfile,
    getPublicUnit: getPublicUnit
  };
})(globalThis);