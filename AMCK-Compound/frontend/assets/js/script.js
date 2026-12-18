(function () {
  const page = document.body.dataset.page;
  const NAV_ITEMS = [
    ['index.html', 'Dashboard', 'dashboard'],
    ['units.html', 'Units', 'units'],
    ['tenants.html', 'Tenants', 'tenants'],
    ['payments.html', 'Rent & Payments', 'payments'],
    ['payment-history.html', 'Payment History', 'history']
  ];

  const STATUS_CLASSES = {
    Paid: 'badge-paid',
    Overdue: 'badge-overdue',
    Pending: 'badge-pending',
    Vacant: 'badge-vacant',
    Occupied: 'badge-occupied',
    Advance: 'badge-advance',
    Monthly: 'badge-monthly',
    Deposit: 'badge-deposit',
    Unpaid: 'badge-pending'
  };

  const MAX_IMAGES = 10;

  function esc(value) {
    return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
      return {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
      }[c];
    });
  }

  function money(amount) {
    return 'P' + Number(amount || 0).toLocaleString('en-PH', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2
    });
  }

  function fmtDate(iso) {
    if (!iso || !/^\d{4}-\d{2}-\d{2}/.test(iso)) return '-';
    return Api.parseISO(iso).toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'long',
      day: 'numeric'
    });
  }

  function ordinal(n) {
    const suffixes = ['th', 'st', 'nd', 'rd'];
    const v = Number(n) % 100;
    return n + (suffixes[(v - 20) % 10] || suffixes[v] || suffixes[0]);
  }

  function value(v) {
    return v === null || v === undefined || v === '' ? '-' : esc(v);
  }

  function unitLabel(unit) {
    return 'Unit ' + unit.number;
  }

  function badge(status) {
    if (!status) return '<span class="muted">-</span>';
    return '<span class="badge ' + (STATUS_CLASSES[status] || '') + '">' + esc(status) + '</span>';
  }

  function typeBadge(type) {
    if (type === 'deposit') return badge('Deposit');
    return badge(type === 'advance' ? 'Advance' : 'Monthly');
  }

  function yesNo(flag) {
    return flag ? 'Yes' : 'No';
  }

  // One line that describes a unit's 1-month deposit (same text for every tenant of the unit).
  function depositSummary(required, amount, paidOn) {
    if (!required) return 'Not required';
    if (amount === null || amount === undefined) return 'Required (1 month of rent)';
    return money(amount) + (paidOn ? ' (paid on ' + fmtDate(paidOn) + ')' : ' (not yet recorded)');
  }

  function tenantNames(unit) {
    return unit.tenants && unit.tenants.length
      ? unit.tenants.map(function (t) { return esc(t.name); }).join(', ')
      : '<span class="muted">No tenant</span>';
  }

  function emptyState(title, text) {
    return '<div class="empty-state"><h2>' + esc(title) + '</h2><p>' + esc(text) + '</p></div>';
  }

  function toast(message, type) {
    let host = document.getElementById('toast-host');
    if (!host) {
      host = document.createElement('div');
      host.id = 'toast-host';
      host.setAttribute('role', 'status');
      document.body.appendChild(host);
    }
    const el = document.createElement('div');
    el.className = 'toast' + (type === 'error' ? ' toast-error' : '');
    el.textContent = message;
    host.appendChild(el);
    setTimeout(function () {
      el.classList.add('toast-out');
      setTimeout(function () { el.remove(); }, 300);
    }, type === 'error' ? 6500 : 2800);
  }

  let activeModal = null;

  function closeModal() {
    if (!activeModal) return;
    const modal = activeModal;
    activeModal = null;
    modal.overlay.remove();
    document.body.classList.remove('modal-open');
    if (modal.returnFocus && modal.returnFocus.focus) modal.returnFocus.focus();
    if (modal.onClose) modal.onClose();
  }

  function openModal(options) {
    closeModal();
    const overlay = document.createElement('div');
    overlay.className = 'modal-overlay';
    overlay.innerHTML =
      '<div class="modal' + (options.wide ? ' modal-wide' : '') + '" role="dialog" aria-modal="true" aria-labelledby="modal-title">' +
      '<div class="modal-head"><h2 id="modal-title">' + esc(options.title) + '</h2>' +
      '<button type="button" class="icon-btn" data-close-modal aria-label="Close">&times;</button></div>' +
      '<div class="modal-body">' + options.body + '</div></div>';
    overlay.addEventListener('mousedown', function (e) {
      if (e.target === overlay) closeModal();
    });
    activeModal = {
      overlay: overlay,
      returnFocus: document.activeElement,
      onClose: options.onClose
    };
    document.body.appendChild(overlay);
    document.body.classList.add('modal-open');
    const first = overlay.querySelector('.modal-body input:not([readonly]):not([type="file"]), .modal-body select, .modal-body textarea, .modal-body .btn');
    if (first) first.focus();
    return overlay.querySelector('.modal-body');
  }

  function confirmDialog(options) {
    let confirmed = false;
    const body = openModal({
      title: options.title,
      body:
        '<p class="modal-text">' + options.message + '</p>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>' +
        '<button type="button" class="btn ' + (options.danger ? 'btn-danger' : 'btn-primary') + '" data-confirm>' +
        esc(options.confirmText || 'Confirm') + '</button>' +
        '</div>',
      onClose: function () {
        if (!confirmed && options.onCancel) options.onCancel();
      }
    });
    body.querySelector('[data-confirm]').addEventListener('click', function () {
      confirmed = true;
      closeModal();
      if (options.onConfirm) options.onConfirm();
    });
  }

  function showFormError(form, message) {
    const box = form.querySelector('.form-error');
    if (!box) return;
    box.textContent = message;
    box.hidden = false;
  }

  function hideFormError(form) {
    const box = form.querySelector('.form-error');
    if (box) box.hidden = true;
  }

  function bindForm(form, handler) {
    let busy = false;
    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      if (busy) return;
      busy = true;
      try {
        await handler();
      } finally {
        busy = false;
      }
    });
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-close-modal]')) closeModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });

  /* ------------------------------------------------------------------
   * Navigation, login gate (setup / login / forgot / reset), change password
   * ------------------------------------------------------------------ */
  function renderNav() {
    const host = document.getElementById('navbar');
    if (!host) return;
    host.innerHTML =
      '<div class="nav-inner">' +
      '<a class="brand" href="index.html"><span class="brand-icon"></span><span><strong>AMCK Compound</strong><small>Apartment Management System</small></span></a>' +
      '<button type="button" class="nav-toggle" aria-label="Toggle menu" aria-expanded="false">&#9776;</button>' +
      '<nav class="nav-links" id="nav-links" aria-label="Main">' +
      NAV_ITEMS.map(function (item) {
        return '<a href="' + item[0] + '"' + (item[2] === page ? ' class="active" aria-current="page"' : '') + '>' + esc(item[1]) + '</a>';
      }).join('') +
      '<button type="button" class="btn btn-light btn-sm" id="email-btn">Change Email</button>' +
      '<button type="button" class="btn btn-light btn-sm" id="password-btn">Change Password</button>' +
      '<button type="button" class="btn btn-light btn-sm" id="logout-btn">Log out</button>' +
      '</nav></div>';

    const toggle = host.querySelector('.nav-toggle');
    const links = host.querySelector('#nav-links');
    toggle.addEventListener('click', function () {
      const open = links.classList.toggle('open');
      toggle.setAttribute('aria-expanded', String(open));
    });

    host.querySelector('#email-btn').addEventListener('click', openChangeEmail);
    host.querySelector('#password-btn').addEventListener('click', openChangePassword);
    host.querySelector('#logout-btn').addEventListener('click', async function () {
      await Api.logout();
      window.location.reload();
    });
  }

  function openChangeEmail() {
    const body = openModal({
      title: 'Change Email',
      body:
        '<form id="email-form" class="form" novalidate>' +
        '<label class="field"><span>Current password</span>' +
        '<input id="em-password" type="password" autocomplete="current-password" required></label>' +
        '<label class="field"><span>New email address</span>' +
        '<input id="em-new" type="email" autocomplete="email" maxlength="120" required>' +
        '<small>A 6-digit code will be sent to this address.</small></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>' +
        '<button type="submit" class="btn btn-primary">Send Code</button></div></form>'
    });
    const form = body.querySelector('#email-form');
    bindForm(form, async function () {
      hideFormError(form);
      const password = form.querySelector('#em-password').value;
      const newEmail = form.querySelector('#em-new').value.trim();
      if (!password || !newEmail) return showFormError(form, 'Fill in both fields.');
      try {
        const result = await Api.requestEmailChange(password, newEmail);
        closeModal();
        openConfirmEmailChange(result.changeToken, newEmail);
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  function openConfirmEmailChange(changeToken, newEmail) {
    const body = openModal({
      title: 'Enter the Code',
      body:
        '<form id="email-code-form" class="form" novalidate>' +
        '<p class="modal-text">We sent a 6-digit code to <strong>' + esc(newEmail) + '</strong>. It expires in 10 minutes.</p>' +
        '<label class="field"><span>6-digit code</span>' +
        '<input id="em-code" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>' +
        '<button type="submit" class="btn btn-primary">Confirm Email</button></div></form>'
    });
    const form = body.querySelector('#email-code-form');
    bindForm(form, async function () {
      hideFormError(form);
      const code = form.querySelector('#em-code').value.trim();
      if (!/^\d{6}$/.test(code)) return showFormError(form, 'Enter the 6-digit code.');
      try {
        await Api.confirmEmailChange(changeToken, code);
        closeModal();
        toast('Landlord email changed.');
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  function openChangePassword() {
    const body = openModal({
      title: 'Change Password',
      body:
        '<form id="password-form" class="form" novalidate>' +
        '<label class="field"><span>Current password</span>' +
        '<input id="pw-current" type="password" autocomplete="current-password" required></label>' +
        '<label class="field"><span>New password (at least 8 characters)</span>' +
        '<input id="pw-new" type="password" autocomplete="new-password" minlength="8" required></label>' +
        '<label class="field"><span>Confirm new password</span>' +
        '<input id="pw-confirm" type="password" autocomplete="new-password" minlength="8" required></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>' +
        '<button type="submit" class="btn btn-primary">Change Password</button></div></form>'
    });
    const form = body.querySelector('#password-form');
    bindForm(form, async function () {
      hideFormError(form);
      const current = form.querySelector('#pw-current').value;
      const next = form.querySelector('#pw-new').value;
      const confirm = form.querySelector('#pw-confirm').value;
      if (!current || !next || !confirm) return showFormError(form, 'Fill in all three fields.');
      if (next.length < 8) return showFormError(form, 'New password must be at least 8 characters.');
      if (next !== confirm) return showFormError(form, 'New password and confirmation do not match.');
      try {
        await Api.changePassword(current, next, confirm);
        closeModal();
        toast('Password changed.');
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  function renderGate(setupRequired) {
    document.body.classList.add('locked');
    const gate = document.createElement('div');
    gate.className = 'gate';
    document.body.appendChild(gate);

    const header =
      '<div class="gate-icon"></div><h1>AMCK Compound</h1><p class="muted">Apartment Management System</p>';

    const modes = {};

    function setCard(html, onSubmit) {
      gate.innerHTML = '<form class="gate-card" id="gate-form">' + header + html + '</form>';
      const form = gate.querySelector('#gate-form');
      bindForm(form, async function () {
        const err = form.querySelector('.gate-error');
        err.hidden = true;
        try {
          await onSubmit(form);
        } catch (error) {
          err.textContent = error.message || 'Something went wrong. Please try again.';
          err.hidden = false;
        }
      });
      form.querySelectorAll('[data-gate-mode]').forEach(function (btn) {
        btn.addEventListener('click', function () { modes[btn.dataset.gateMode](); });
      });
      const first = form.querySelector('input');
      if (first) first.focus();
      return form;
    }

    function notice(text) {
      return text ? '<p class="gate-notice" role="status">' + esc(text) + '</p>' : '';
    }

    modes.setup = function () {
      setCard(
        '<p class="gate-hint">First-time setup: create the landlord account.</p>' +
        '<label for="g-email">Landlord email</label>' +
        '<input id="g-email" type="email" autocomplete="email" placeholder="you@example.com" required>' +
        '<label for="g-pass">Password (at least 8 characters)</label>' +
        '<input id="g-pass" type="password" autocomplete="new-password" minlength="8" required>' +
        '<label for="g-confirm">Confirm password</label>' +
        '<input id="g-confirm" type="password" autocomplete="new-password" minlength="8" required>' +
        '<p class="gate-error" role="alert" hidden></p>' +
        '<button class="btn btn-primary btn-block" type="submit">Create Account</button>',
        async function (form) {
          const pass = form.querySelector('#g-pass').value;
          if (pass !== form.querySelector('#g-confirm').value) throw new Error('Password and confirmation do not match.');
          await Api.setup(form.querySelector('#g-email').value.trim(), pass, form.querySelector('#g-confirm').value);
          window.location.href = 'index.html';
        }
      );
    };

    modes.login = function (message) {
      setCard(
        notice(typeof message === 'string' ? message : '') +
        '<label for="g-pass">Password</label>' +
        '<input id="g-pass" type="password" autocomplete="current-password" placeholder="Enter password" required>' +
        '<p class="gate-error" role="alert" hidden></p>' +
        '<button class="btn btn-primary btn-block" type="submit">Enter</button>' +
        '<button type="button" class="link-btn" data-gate-mode="forgot">Forgot password?</button>',
        async function (form) {
          const input = form.querySelector('#g-pass');
          try {
            await Api.login(input.value);
          } catch (error) {
            input.select();
            throw error;
          }
          window.location.href = 'index.html';
        }
      );
    };

    modes.forgot = function () {
      setCard(
        '<p class="gate-hint">Enter the landlord email saved for this account. We will email you a 6-digit code.</p>' +
        '<label for="g-email">Landlord email</label>' +
        '<input id="g-email" type="email" autocomplete="email" required>' +
        '<p class="gate-error" role="alert" hidden></p>' +
        '<button class="btn btn-primary btn-block" type="submit">Send Code</button>' +
        '<button type="button" class="link-btn" data-gate-mode="login">Back to login</button>',
        async function (form) {
          const email = form.querySelector('#g-email').value.trim();
          await Api.forgotPassword(email);
          modes.reset(email, 'If that is the saved landlord email, a 6-digit code was sent. It expires in 10 minutes.');
        }
      );
    };

    modes.reset = function (email, message) {
      setCard(
        notice(message) +
        '<label for="g-email">Landlord email</label>' +
        '<input id="g-email" type="email" autocomplete="email" value="' + esc(email || '') + '" required>' +
        '<label for="g-code">6-digit code</label>' +
        '<input id="g-code" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" placeholder="123456" required>' +
        '<label for="g-pass">New password (at least 8 characters)</label>' +
        '<input id="g-pass" type="password" autocomplete="new-password" minlength="8" required>' +
        '<label for="g-confirm">Confirm new password</label>' +
        '<input id="g-confirm" type="password" autocomplete="new-password" minlength="8" required>' +
        '<p class="gate-error" role="alert" hidden></p>' +
        '<button class="btn btn-primary btn-block" type="submit">Reset Password</button>' +
        '<button type="button" class="link-btn" data-gate-mode="login">Back to login</button>',
        async function (form) {
          const pass = form.querySelector('#g-pass').value;
          if (pass !== form.querySelector('#g-confirm').value) throw new Error('Password and confirmation do not match.');
          await Api.resetPassword(
            form.querySelector('#g-email').value.trim(),
            form.querySelector('#g-code').value.trim(),
            pass,
            form.querySelector('#g-confirm').value
          );
          modes.login('Password reset. Please log in with your new password.');
        }
      );
    };

    if (setupRequired) modes.setup();
    else modes.login();
  }

  /* ------------------------------------------------------------------
   * Pictures: resize in the browser, picker with thumbnails, slideshow
   * ------------------------------------------------------------------ */
  function loadImageFile(file) {
    return new Promise(function (resolve, reject) {
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        reject(new Error('Could not read "' + file.name + '". Please choose a JPG, PNG or WebP picture.'));
      };
      img.src = url;
    });
  }

  function canvasToBlob(canvas, quality) {
    return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', quality); });
  }

  // Longest side at most 1200 px, JPEG, about 300 KB or less.
  async function resizeImage(file) {
    const MAX_SIDE = 1200;
    const TARGET_BYTES = 300 * 1024;
    const img = await loadImageFile(file);
    const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
    let width = Math.max(1, Math.round(img.naturalWidth * scale));
    let height = Math.max(1, Math.round(img.naturalHeight * scale));
    let blob = null;

    for (let attempt = 0; attempt < 6; attempt += 1) {
      const canvas = document.createElement('canvas');
      canvas.width = width;
      canvas.height = height;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, width, height);
      ctx.drawImage(img, 0, 0, width, height);
      const qualities = [0.85, 0.75, 0.65, 0.55, 0.45];
      for (let i = 0; i < qualities.length; i += 1) {
        blob = await canvasToBlob(canvas, qualities[i]);
        if (blob && blob.size <= TARGET_BYTES) return blob;
      }
      width = Math.max(1, Math.round(width * 0.85));
      height = Math.max(1, Math.round(height * 0.85));
    }
    if (!blob) throw new Error('Could not process "' + file.name + '".');
    return blob;
  }

  /**
   * Picture picker used by Add Unit and Edit Unit.
   * existing: [pictureId, ...] already saved. Returns an object to read the result on save.
   */
  function createImagePicker(host, existing) {
    const items = (existing || []).map(function (id) {
      return { kind: 'existing', id: id, url: Api.imageUrl(id) };
    });
    const removedIds = [];

    host.innerHTML =
      '<div class="picker">' +
      '<div class="picker-top"><label class="btn btn-light btn-sm picker-add">Add pictures' +
      '<input type="file" accept="image/jpeg,image/png,image/webp" multiple hidden></label>' +
      '<span class="muted picker-count"></span></div>' +
      '<p class="form-error picker-error" role="alert" hidden></p>' +
      '<div class="thumb-grid"></div></div>';

    const input = host.querySelector('input[type="file"]');
    const grid = host.querySelector('.thumb-grid');
    const countEl = host.querySelector('.picker-count');
    const errEl = host.querySelector('.picker-error');

    function setError(message) {
      errEl.textContent = message || '';
      errEl.hidden = !message;
    }

    function draw() {
      countEl.textContent = items.length + ' / ' + MAX_IMAGES + ' pictures';
      grid.innerHTML = items.map(function (item, index) {
        return '<div class="thumb"><img src="' + esc(item.url) + '" alt="Unit picture ' + (index + 1) + '">' +
          '<button type="button" class="thumb-remove" data-index="' + index + '" aria-label="Remove picture ' + (index + 1) + '">&times;</button></div>';
      }).join('');
    }

    grid.addEventListener('click', function (e) {
      const btn = e.target.closest('.thumb-remove');
      if (!btn) return;
      const item = items.splice(Number(btn.dataset.index), 1)[0];
      if (item.kind === 'existing') removedIds.push(item.id);
      else URL.revokeObjectURL(item.url);
      setError('');
      draw();
    });

    input.addEventListener('change', async function () {
      const files = Array.prototype.slice.call(input.files || []);
      input.value = '';
      setError('');
      if (!files.length) return;

      if (items.length + files.length > MAX_IMAGES) {
        setError('You can only have ' + MAX_IMAGES + ' pictures per unit. You chose ' + files.length +
          ' more but only ' + Math.max(0, MAX_IMAGES - items.length) + ' can be added.');
        return;
      }

      countEl.textContent = 'Processing pictures...';
      try {
        for (let i = 0; i < files.length; i += 1) {
          const blob = await resizeImage(files[i]);
          items.push({ kind: 'new', blob: blob, url: URL.createObjectURL(blob) });
        }
      } catch (error) {
        setError(error.message);
      }
      draw();
    });

    draw();

    return {
      newBlobs: function () {
        return items.filter(function (i) { return i.kind === 'new'; }).map(function (i) { return i.blob; });
      },
      removedIds: function () { return removedIds.slice(); }
    };
  }

  // Uploads one picture at a time. Returns the number of failures.
  async function savePictures(unitId, picker, onProgress) {
    let failures = 0;
    const removed = picker.removedIds();
    for (let i = 0; i < removed.length; i += 1) {
      try { await Api.deleteImage(removed[i]); } catch (error) { failures += 1; }
    }
    const blobs = picker.newBlobs();
    for (let i = 0; i < blobs.length; i += 1) {
      if (onProgress) onProgress(i + 1, blobs.length);
      try { await Api.uploadImage(unitId, blobs[i]); } catch (error) {
        failures += 1;
        toast(error.message, 'error');
      }
    }
    return failures;
  }

  function slideshowHTML(ids) {
    if (!ids || !ids.length) {
      return '<div class="slideshow slideshow-empty"><div class="slide-placeholder"><span aria-hidden="true">&#127968;</span><p>No pictures yet</p></div></div>';
    }
    const multi = ids.length > 1;
    return '<div class="slideshow" data-slideshow data-count="' + ids.length + '">' +
      '<div class="slide-track">' +
      ids.map(function (id, i) {
        return '<div class="slide"><img src="' + esc(Api.imageUrl(id)) + '" alt="Unit picture ' + (i + 1) + ' of ' + ids.length + '"' + (i > 0 ? ' loading="lazy"' : '') + '></div>';
      }).join('') +
      '</div>' +
      (multi
        ? '<button type="button" class="slide-btn slide-prev" aria-label="Previous picture">&#10094;</button>' +
          '<button type="button" class="slide-btn slide-next" aria-label="Next picture">&#10095;</button>' +
          '<div class="slide-dots">' +
          ids.map(function (id, i) {
            return '<button type="button" class="slide-dot' + (i === 0 ? ' active' : '') + '" data-dot="' + i + '" aria-label="Go to picture ' + (i + 1) + '"></button>';
          }).join('') +
          '</div>'
        : '') +
      '</div>';
  }

  function initSlideshow(root) {
    root.querySelectorAll('[data-slideshow]').forEach(function (box) {
      const count = Number(box.dataset.count);
      const track = box.querySelector('.slide-track');
      const dots = box.querySelectorAll('.slide-dot');
      let index = 0;

      function go(i) {
        index = (i + count) % count;
        track.style.transform = 'translateX(-' + (index * 100) + '%)';
        dots.forEach(function (d, n) { d.classList.toggle('active', n === index); });
      }

      const prev = box.querySelector('.slide-prev');
      const next = box.querySelector('.slide-next');
      if (prev) prev.addEventListener('click', function () { go(index - 1); });
      if (next) next.addEventListener('click', function () { go(index + 1); });
      dots.forEach(function (d) {
        d.addEventListener('click', function () { go(Number(d.dataset.dot)); });
      });

      // Swipe on phones
      let startX = null;
      let startY = null;
      box.addEventListener('touchstart', function (e) {
        startX = e.touches[0].clientX;
        startY = e.touches[0].clientY;
      }, { passive: true });
      box.addEventListener('touchend', function (e) {
        if (startX === null) return;
        const dx = e.changedTouches[0].clientX - startX;
        const dy = e.changedTouches[0].clientY - startY;
        startX = null;
        if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) go(dx < 0 ? index + 1 : index - 1);
      }, { passive: true });
    });
  }

  /* ------------------------------------------------------------------
   * Shared pieces: tables, mark-as-paid, share link, unit details
   * ------------------------------------------------------------------ */
  function nextDueAfter(unit) {
    const current = Api.parseISO(unit.dueDate);
    const target = new Date(current.getFullYear(), current.getMonth() + 1, 1);
    const lastDay = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
    target.setDate(Math.min(Number(unit.dueDay), lastDay));
    return Api.toISO(target);
  }

  function paymentsTable(payments) {
    return (
      '<div class="table-wrap"><table><thead><tr><th>Date Paid</th><th>Type</th><th>Covered Due Date</th><th class="num">Amount</th></tr></thead><tbody>' +
      payments.map(function (p) {
        return '<tr><td>' + fmtDate(p.paidOn) + '</td><td>' + typeBadge(p.paymentType) + '</td><td>' +
          (p.paymentType === 'deposit' ? '-' : fmtDate(p.dueDate)) +
          '</td><td class="num">' + money(p.amount) + '</td></tr>';
      }).join('') +
      '</tbody></table></div>'
    );
  }

  async function markPaidFlow(unitId, done) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;
    const isFirst = !unit.lastPaidOn;
    const todayIso = Api.toISO(new Date());
    // Recording the advance BEFORE the move-in date makes today the move-in date.
    const movesUp = isFirst && unit.movedInOn && unit.movedInOn > todayIso;
    // The advance pays for the move-in month, so the next due date does not move.
    // Every later payment moves it one month ahead.
    let nextDue;
    if (movesUp) {
      nextDue = fmtDate(nextDueAfter({ dueDate: todayIso, dueDay: Api.parseISO(todayIso).getDate() }));
    } else {
      nextDue = isFirst ? fmtDate(unit.dueDate) : fmtDate(nextDueAfter(unit));
    }

    let message;
    if (movesUp) {
      message = 'Record the <strong>advance payment</strong> for <strong>' + esc(unitLabel(unit)) + '</strong>: ' +
        money(unit.rent) + ' (one month of rent).' +
        '<br>The tenants have not moved in yet (move-in date: ' + fmtDate(unit.movedInOn) + '). ' +
        'Recording the advance today sets their move-in date to <strong>' + fmtDate(todayIso) + '</strong>, ' +
        'and the next due date becomes <strong>' + nextDue + '</strong>.' +
        '<br>A welcome email will be sent to every tenant in the unit.';
    } else if (isFirst) {
      message = 'Record the <strong>advance payment</strong> for <strong>' + esc(unitLabel(unit)) + '</strong>: ' +
        money(unit.rent) + ' (one month of rent).' +
        '<br>It covers the move-in month' + (unit.movedInOn ? ' starting <strong>' + fmtDate(unit.movedInOn) + '</strong>' : '') +
        '. The next due date stays <strong>' + nextDue + '</strong>.' +
        '<br>A welcome email will be sent to every tenant in the unit.';
    } else {
      message = 'Mark <strong>' + esc(unitLabel(unit)) + '</strong> as paid for <strong>' +
        fmtDate(unit.dueDate) + '</strong> (' + money(unit.rent) + ')?' +
        '<br>The next due date will be <strong>' + nextDue + '</strong>.' +
        '<br>A receipt will be emailed to each tenant.';
    }

    confirmDialog({
      title: isFirst ? 'Record Advance Payment' : 'Mark as Paid',
      message: message,
      confirmText: isFirst ? 'Record Advance' : 'Mark as Paid',
      onConfirm: async function () {
        try {
          const result = await Api.markPaid(unitId);
          if (result.emailsFailed > 0) {
            toast(unitLabel(unit) + ' marked as paid, but ' + result.emailsFailed + ' email(s) could not be sent' +
              (result.emailError ? ': ' + result.emailError : '.'), 'error');
          } else {
            toast(unitLabel(unit) + ' marked as paid. ' + result.emailsSent + ' email(s) sent.');
          }
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  async function recordDepositFlow(unitId, done) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;
    const amount = unit.depositAmount !== null && unit.depositAmount !== undefined ? unit.depositAmount : unit.rent;
    confirmDialog({
      title: 'Record Deposit',
      message: 'Record the <strong>1-month deposit</strong> for <strong>' + esc(unitLabel(unit)) + '</strong>: ' +
        money(amount) + '.' +
        '<br>A deposit is not rent: it does not change the due date or the paid status.' +
        '<br>A receipt will be emailed to each tenant.',
      confirmText: 'Record Deposit',
      onConfirm: async function () {
        try {
          const result = await Api.recordDeposit(unitId);
          if (result.emailsFailed > 0) {
            toast('Deposit recorded, but ' + result.emailsFailed + ' email(s) could not be sent' +
              (result.emailError ? ': ' + result.emailError : '.'), 'error');
          } else {
            toast('Deposit recorded for ' + unitLabel(unit) + '. ' + result.emailsSent + ' email(s) sent.');
          }
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text);
    }
    return Promise.reject(new Error('Clipboard not available'));
  }

  function shareUrl(unit) {
    const url = new URL('unit-share.html', window.location.href);
    url.searchParams.set('t', unit.shareToken);
    return url.href;
  }

  function shareUnit(unit) {
    if (!unit.shareToken) {
      toast('This unit has no share link yet. Reload the page and try again.', 'error');
      return;
    }
    const link = shareUrl(unit);
    copyText(link).then(
      function () { toast('Share link copied. Anyone with it can see this unit\'s pictures and details.'); },
      function () { window.prompt('Copy this share link:', link); }
    );
  }

  function historySection(history) {
    if (!history.length) return '<p class="muted">No former tenants yet.</p>';
    return '<div class="history-list">' + history.map(function (h) {
      return '<details class="history-item"><summary><strong>' + esc(h.name) + '</strong>' +
        '<span class="muted"> &middot; ' + fmtDate(h.movedInOn) + ' to ' + fmtDate(h.movedOutOn) + '</span></summary>' +
        '<div class="history-body">' +
        '<p class="history-contact">' + esc(h.mobile) + ' &middot; ' + esc(h.email) + '</p>' +
        '<div class="detail-grid">' +
        '<div><span class="label">Moved in</span><strong>' + fmtDate(h.movedInOn) + '</strong></div>' +
        '<div><span class="label">Moved out</span><strong>' + fmtDate(h.movedOutOn) + '</strong></div>' +
        '</div>' +
        (h.payments && h.payments.length
          ? paymentsTable(h.payments)
          : '<p class="muted">No payments were recorded during their stay.</p>') +
        '</div></details>';
    }).join('') + '</div>';
  }

  async function openUnitDetails(unitId, refresh) {
    const results = await Promise.all([
      Api.getUnit(unitId),
      Api.getPayments(unitId),
      Api.getTenantHistory(unitId).catch(function () { return []; })
    ]);
    const unit = results[0];
    const payments = results[1];
    const history = results[2];
    if (!unit) return;
    const occupied = unit.occupancy === 'occupied';
    const tenants = unit.tenants && unit.tenants.length
      ? '<ul class="plain-list">' + unit.tenants.map(function (t) {
          return '<li><strong>' + esc(t.name) + '</strong><span>' + esc(t.mobile) + ' &middot; ' + esc(t.email) + '</span></li>';
        }).join('') + '</ul>'
      : '<p class="muted">No tenant assigned.</p>';

    const body = openModal({
      title: unitLabel(unit),
      wide: true,
      body:
        slideshowHTML(unit.images) +
        '<div class="detail-grid">' +
        '<div><span class="label">Occupancy</span>' + badge(occupied ? 'Occupied' : 'Vacant') + '</div>' +
        '<div><span class="label">Payment Status</span>' + badge(unit.paymentStatus) + '</div>' +
        '<div><span class="label">Rent Amount</span><strong>' + money(unit.rent) + '</strong></div>' +
        '<div><span class="label">Rent Schedule</span><strong>' + (occupied ? 'Every ' + ordinal(unit.dueDay) + ' of the month' : '-') + '</strong></div>' +
        '<div><span class="label">Next Due Date</span><strong>' + fmtDate(unit.dueDate) + '</strong></div>' +
        '<div><span class="label">Outstanding Balance</span><strong>' + money(unit.balance) + '</strong></div>' +
        '<div><span class="label">Floors</span><strong>' + value(unit.floors) + '</strong></div>' +
        '<div><span class="label">Bedrooms</span><strong>' + value(unit.bedrooms) + '</strong></div>' +
        '<div><span class="label">Bathrooms</span><strong>' + value(unit.bathrooms) + '</strong></div>' +
        '<div><span class="label">Sink</span><strong>' + yesNo(unit.hasSink) + '</strong></div>' +
        '<div><span class="label">Laundry Area</span><strong>' + yesNo(unit.hasLaundry) + '</strong></div>' +
        '<div><span class="label">1-Month Deposit</span><strong>' + esc(depositSummary(unit.requiresDeposit, unit.depositAmount, unit.depositPaidOn)) + '</strong></div>' +
        '</div>' +
        (unit.notes ? '<div class="detail-section"><h3>Additional Details</h3><p>' + esc(unit.notes) + '</p></div>' : '') +
        '<div class="detail-section"><h3>Tenants</h3>' + tenants + '</div>' +
        (occupied
          ? '<div class="detail-section"><h3>Payment History</h3>' +
            (payments.length ? paymentsTable(payments) : '<p class="muted">No payments recorded yet.</p>') + '</div>'
          : '') +
        '<div class="detail-section"><h3>Tenant History</h3>' + historySection(history) + '</div>' +
        '<div class="modal-actions">' +
        (occupied && unit.paymentStatus !== 'Paid' ? '<button type="button" class="btn btn-primary" data-detail="pay">' + (unit.lastPaidOn ? 'Mark as Paid' : 'Record Advance') + '</button>' : '') +
        (occupied && unit.requiresDeposit && unit.lastPaidOn && !unit.depositPaidOn ? '<button type="button" class="btn btn-ghost" data-detail="deposit">Record Deposit</button>' : '') +
        '<button type="button" class="btn btn-ghost" data-detail="share">Share</button>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    initSlideshow(body);

    const payBtn = body.querySelector('[data-detail="pay"]');
    const shareBtn = body.querySelector('[data-detail="share"]');
    const depositBtn = body.querySelector('[data-detail="deposit"]');
    if (depositBtn) {
      depositBtn.addEventListener('click', function () {
        recordDepositFlow(unitId, async function () {
          if (refresh) await refresh();
          await openUnitDetails(unitId, refresh);
        });
      });
    }
    if (payBtn) {
      payBtn.addEventListener('click', function () {
        markPaidFlow(unitId, async function () {
          if (refresh) await refresh();
          await openUnitDetails(unitId, refresh);
        });
      });
    }
    if (shareBtn) {
      shareBtn.addEventListener('click', function () { shareUnit(unit); });
    }
  }

  /* ------------------------------------------------------------------
   * Dashboard
   * ------------------------------------------------------------------ */
  function initDashboard() {
    const grid = document.getElementById('stats-grid');
    const unpaidList = document.getElementById('unpaid-list');
    const unpaidTotal = document.getElementById('unpaid-total');
    const subtitle = document.getElementById('dashboard-subtitle');

    function monthLabel(ym) {
      const parts = ym.split('-');
      return new Date(Number(parts[0]), Number(parts[1]) - 1, 1)
        .toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
    }

    async function render() {
      const dash = await Api.getDashboard();
      const stats = dash.stats;
      subtitle.textContent = 'Overview for ' + monthLabel(dash.month);

      const cards = [
        ['Total Units', stats.total, false],
        ['Occupied Units', stats.occupied, false],
        ['Vacant Units', stats.vacant, false],
        ['Paid Units', stats.paid, false],
        ['Pending Units', stats.pending, false],
        ['Overdue', stats.overdue, stats.overdue > 0],
        ['Expected Rent', money(stats.expected), false],
        ['Collected This Month', money(stats.collected), false]
      ];

      grid.innerHTML = cards.map(function (c) {
        return '<article class="stat-card' + (c[2] ? ' is-alert' : '') + '"><span class="stat-label">' +
          esc(c[0]) + '</span><strong class="stat-value">' + esc(c[1]) + '</strong></article>';
      }).join('');

      const units = dash.unpaidUnits || [];
      unpaidTotal.textContent = units.length ? 'Total outstanding: ' + money(dash.totalUnpaidBalance) : '';

      if (!units.length) {
        unpaidList.innerHTML = emptyState('No unpaid balances', 'Units with overdue rent will appear here.');
        return;
      }

      unpaidList.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Unit</th><th>Tenants</th><th class="num">Rent</th><th class="num">Unpaid Months</th><th>Oldest Due Date</th><th class="num">Days Overdue</th><th class="num">Balance</th><th></th></tr></thead><tbody>' +
        units.map(function (u) {
          return '<tr data-id="' + esc(u.id) + '">' +
            '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
            '<td>' + tenantNames(u) + '</td>' +
            '<td class="num">' + money(u.rent) + '</td>' +
            '<td class="num">' + esc(u.cyclesDue) + '</td>' +
            '<td>' + fmtDate(u.dueDate) + '</td>' +
            '<td class="num">' + esc(u.daysOverdue) + '</td>' +
            '<td class="num"><strong>' + money(u.balance) + '</strong></td>' +
            '<td class="actions"><button type="button" class="btn btn-sm btn-primary" data-action="pay">' +
            (u.lastPaidOn ? 'Mark as Paid' : 'Record Advance') + '</button></td></tr>';
        }).join('') +
        '</tbody></table></div>';
    }

    unpaidList.addEventListener('click', function (e) {
      const btn = e.target.closest('[data-action]');
      if (!btn) return;
      const id = btn.closest('tr').dataset.id;
      if (btn.dataset.action === 'view') openUnitDetails(id, render);
      if (btn.dataset.action === 'pay') markPaidFlow(id, render);
    });

    render();
  }

  /* ------------------------------------------------------------------
   * Units page
   * ------------------------------------------------------------------ */
  async function openUnitForm(unitId, done) {
    const editing = unitId ? await Api.getUnit(unitId) : null;
    const body = openModal({
      title: editing ? 'Edit Unit' : 'Add Unit',
      wide: true,
      body:
        '<form class="form" id="unit-form">' +
        '<div class="form-grid">' +
        '<label class="field"><span>Unit Number (1 to 999)</span>' +
        '<input name="number" required maxlength="3" inputmode="numeric" pattern="[1-9][0-9]{0,2}" autocomplete="off" ' +
        'title="Digits only, from 1 to 999" placeholder="e.g. 101"></label>' +
        '<label class="field"><span>Floors (1 to 10)</span><input name="floors" type="number" inputmode="numeric" min="1" max="10" step="1" required></label>' +
        '<label class="field"><span>Bedrooms (0 to 10)</span><input name="bedrooms" type="number" inputmode="numeric" min="0" max="10" step="1" required></label>' +
        '<label class="field"><span>Bathrooms (0 to 10)</span><input name="bathrooms" type="number" inputmode="numeric" min="0" max="10" step="1" required></label>' +
        '<label class="field"><span>Does this unit have a sink?</span><select name="hasSink" required>' +
        '<option value="">Select</option><option value="yes">Yes</option><option value="no">No</option></select></label>' +
        '<label class="field"><span>Does this unit have a laundry area?</span><select name="hasLaundry" required>' +
        '<option value="">Select</option><option value="yes">Yes</option><option value="no">No</option></select></label>' +
        '<label class="field"><span>Does this unit require a 1-month deposit?</span><select name="requiresDeposit" required>' +
        '<option value="">Select</option><option value="yes">Yes</option><option value="no">No</option></select></label>' +
        (!editing
          ? '<label class="field"><span>Monthly Rent (P)</span><input name="rent" type="number" inputmode="decimal" min="1" max="9999999" step="any" required></label>'
          : '') +
        '</div>' +
        (!editing ? '<p class="muted small">A new unit starts as Vacant. It becomes Occupied when you add its first tenant, and that tenant sets the due date.</p>' : '') +
        '<label class="field"><span>Additional Details</span><textarea name="notes" rows="3" maxlength="300" placeholder="Other details about this unit"></textarea></label>' +
        '<div class="field"><span>Pictures (up to ' + MAX_IMAGES + ')</span><div id="picker-host"></div></div>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary" id="unit-save">' +
        (editing ? 'Save Changes' : 'Add Unit') + '</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#unit-form');
    const picker = createImagePicker(body.querySelector('#picker-host'), editing ? editing.images : []);
    if (editing) {
      form.elements.number.value = editing.number;
      form.elements.floors.value = editing.floors === null ? '' : editing.floors;
      form.elements.bedrooms.value = editing.bedrooms === null ? '' : editing.bedrooms;
      form.elements.bathrooms.value = editing.bathrooms === null ? '' : editing.bathrooms;
      form.elements.hasSink.value = editing.hasSink ? 'yes' : 'no';
      form.elements.hasLaundry.value = editing.hasLaundry ? 'yes' : 'no';
      form.elements.requiresDeposit.value = editing.requiresDeposit ? 'yes' : 'no';
      form.elements.notes.value = editing.notes || '';
    }

    bindForm(form, async function () {
      hideFormError(form);
      const data = Object.fromEntries(new FormData(form).entries());
      const saveBtn = form.querySelector('#unit-save');
      saveBtn.disabled = true;
      try {
        let savedId = unitId;
        if (editing) {
          await Api.updateUnit(unitId, data);
        } else {
          // The unit is created first, then its pictures are uploaded one at a time.
          const created = await Api.addUnit(data);
          savedId = created.id;
        }

        const failures = await savePictures(savedId, picker, function (n, total) {
          saveBtn.textContent = 'Uploading picture ' + n + ' of ' + total + '...';
        });
        toast((editing ? 'Unit updated.' : 'Unit added.') + (failures ? ' Some pictures could not be saved.' : ''), failures ? 'error' : undefined);
        closeModal();
        if (done) await done();
      } catch (error) {
        saveBtn.disabled = false;
        saveBtn.textContent = editing ? 'Save Changes' : 'Add Unit';
        showFormError(form, error.message);
      }
    });
  }

  async function confirmDeleteUnits(ids, done) {
    let label = ids.length + ' units';
    if (ids.length === 1) {
      const unit = await Api.getUnit(ids[0]);
      if (unit) label = unitLabel(unit);
    }

    confirmDialog({
      title: 'Delete Unit' + (ids.length > 1 ? 's' : ''),
      message: 'Delete <strong>' + esc(label) + '</strong>? Its pictures and payment history are deleted too. This cannot be undone.',
      confirmText: 'Delete',
      danger: true,
      onConfirm: async function () {
        try {
          await Api.deleteUnits(ids);
          toast(ids.length > 1 ? 'Units deleted.' : 'Unit deleted.');
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  function initUnits() {
    const state = { search: '', filter: 'all', selected: new Set() };
    const list = document.getElementById('units-list');
    const bulkBtn = document.getElementById('bulk-delete');

    function updateBulk() {
      const count = state.selected.size;
      bulkBtn.disabled = count === 0;
      bulkBtn.textContent = count ? 'Delete Selected (' + count + ')' : 'Delete Selected';
      const selectAll = document.getElementById('select-all');
      if (selectAll) {
        const boxes = list.querySelectorAll('.row-check:not(:disabled)');
        selectAll.checked = boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.checked; });
        selectAll.disabled = boxes.length === 0;
      }
    }

    async function render() {
      const all = await Api.getUnits();
      const term = state.search.trim().toLowerCase();
      const vacantIds = all.filter(function (u) { return u.occupancy === 'vacant'; }).map(function (u) { return u.id; });
      state.selected = new Set(Array.from(state.selected).filter(function (id) { return vacantIds.indexOf(id) !== -1; }));

      const rows = all.filter(function (u) {
        const matchText = !term ||
          String(u.number).toLowerCase().indexOf(term) !== -1 ||
          (u.tenants && u.tenants.some(function (t) { return t.name.toLowerCase().indexOf(term) !== -1; }));
        const f = state.filter;
        let matchFilter = true;
        if (f === 'occupied' || f === 'vacant') matchFilter = u.occupancy === f;
        else if (f !== 'all') matchFilter = String(u.paymentStatus || '').toLowerCase() === f;
        return matchText && matchFilter;
      });

      let table = '';
      if (rows.length) {
        table =
          '<div class="table-wrap"><table><thead><tr>' +
          '<th><input type="checkbox" id="select-all" aria-label="Select all vacant units"></th>' +
          '<th>Unit</th><th>Occupancy</th><th>Tenants</th><th class="num">Rent</th><th>Next Due</th><th>Payment</th><th></th></tr></thead><tbody>' +
          rows.map(function (u) {
            const vacant = u.occupancy === 'vacant';
            let payAction = '';

            if (!vacant) {
              payAction = u.paymentStatus === 'Paid'
                ? '<button type="button" class="btn btn-sm btn-soft" disabled>Paid</button>'
                : '<button type="button" class="btn btn-sm btn-primary" data-action="pay">Mark as Paid</button>';
            }
            return '<tr data-id="' + esc(u.id) + '">' +
              '<td><input type="checkbox" class="row-check" aria-label="Select ' + esc(unitLabel(u)) + '"' +
              (vacant ? '' : ' disabled title="Only vacant units can be deleted"') +
              (state.selected.has(u.id) ? ' checked' : '') + '></td>' +
              '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
              '<td>' + badge(vacant ? 'Vacant' : 'Occupied') + '</td>' +
              '<td>' + tenantNames(u) + '</td>' +
              '<td class="num">' + money(u.rent) + '</td>' +
              '<td>' + fmtDate(u.dueDate) + '</td>' +
              '<td>' + badge(u.paymentStatus) + (Number(u.balance) > 0 ? '<span class="cell-note">' + money(u.balance) + ' unpaid</span>' : '') + '</td>' +
              '<td class="actions">' + payAction +
              '<button type="button" class="btn btn-sm btn-ghost" data-action="edit">Edit</button>' +
              '<button type="button" class="btn btn-sm btn-danger-soft" data-action="delete"' + (vacant ? '' : ' disabled title="Only vacant units can be deleted"') + '>Delete</button>' +
              '</td></tr>';
          }).join('') +
          '</tbody></table></div>';
      } else {
        table = all.length
          ? emptyState('No matching units', 'Try a different search or filter.')
          : emptyState('No units yet', 'Add your first unit to get started.');
      }

      list.innerHTML = table;
      updateBulk();
    }

    list.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-action]');
      if (!btn || btn.disabled) return;
      const row = btn.closest('tr');
      const id = row ? row.dataset.id : null;
      switch (btn.dataset.action) {
        case 'view': openUnitDetails(id, render); break;
        case 'pay': markPaidFlow(id, render); break;
        case 'edit': openUnitForm(id, render); break;
        case 'delete': confirmDeleteUnits([id], render); break;
      }
    });

    list.addEventListener('change', function (e) {
      const target = e.target;
      if (target.classList.contains('row-check')) {
        const id = target.closest('tr').dataset.id;
        if (target.checked) state.selected.add(id);
        else state.selected.delete(id);
        updateBulk();
      } else if (target.id === 'select-all') {
        list.querySelectorAll('.row-check:not(:disabled)').forEach(function (box) {
          box.checked = target.checked;
          const id = box.closest('tr').dataset.id;
          if (target.checked) state.selected.add(id);
          else state.selected.delete(id);
        });
        updateBulk();
      }
    });

    document.getElementById('unit-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    document.getElementById('unit-filter').addEventListener('change', function (e) {
      state.filter = e.target.value;
      render();
    });

    bulkBtn.addEventListener('click', function () {
      confirmDeleteUnits(Array.from(state.selected), render);
    });

    document.getElementById('add-unit').addEventListener('click', function () {
      openUnitForm(null, render);
    });

    render();
  }

  /* ------------------------------------------------------------------
   * Tenants
   * ------------------------------------------------------------------ */
  async function openTenantForm(tenantId, done) {
    const results = await Promise.all([
      tenantId ? Api.getTenant(tenantId) : Promise.resolve(null),
      Api.getUnits()
    ]);
    const editing = results[0];
    const units = results[1];

    if (!units.length) {
      openModal({
        title: 'Add Tenant',
        body:
          '<p class="modal-text">Add a unit first before assigning tenants.</p>' +
          '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Close</button><a class="btn btn-primary" href="units.html">Go to Units</a></div>'
      });
      return;
    }

    const unitsById = {};
    units.forEach(function (u) { unitsById[u.id] = u; });

    const unitField = editing
      ? '<label class="field"><span>Assigned Unit</span><input value="Unit ' + esc(editing.unitNumber) + '" readonly></label>'
      : '<label class="field"><span>Assigned Unit</span><select name="unitId" required>' +
        '<option value="">Select a unit</option>' +
        units.map(function (u) {
          return '<option value="' + esc(u.id) + '">' + esc(unitLabel(u)) + ' (' + (u.occupancy === 'occupied' ? 'Occupied' : 'Vacant') + ')</option>';
        }).join('') +
        '</select></label>';

    const dueField = editing
      ? '<label class="field"><span>Due Date (day of the month, 1 to 31)</span>' +
        '<input name="dueDay" type="number" inputmode="numeric" min="1" max="31" step="1" required>' +
        '<small>This changes the due date for all tenants in this unit.</small></label>'
      : '<label class="field" id="due-new" hidden><span>Move-in Date (mm/dd/yyyy)</span>' +
        '<input name="moveInDate" type="date">' +
        '<small>This is the first tenant for this unit, so the move-in date sets the unit\'s due date. Rent is due on this day of the month, and the next due date is one month after move-in. Tenants added later share it.</small></label>' +
        '<div class="field" id="due-existing" hidden><span>Due date</span><strong id="due-existing-text"></strong>' +
        '<small>Set by the first tenant. It is the same for everyone in the unit.</small></div>' +
        '<label class="field" id="deposit-new" hidden><span>Deposit Amount (1 month)</span>' +
        '<input name="depositAmount" type="number" inputmode="decimal" min="1" max="9999999" step="any">' +
        '<small>This unit requires a 1-month deposit. It is filled in automatically with the unit\'s rent. Use Record Deposit on the Rent &amp; Payments page when you receive it.</small></label>' +
        '<div class="field" id="deposit-existing" hidden><span>Deposit</span><strong id="deposit-existing-text"></strong>' +
        '<small>Set by the first tenant. It is the same for everyone in the unit.</small></div>';

    const body = openModal({
      title: editing ? 'Edit Tenant' : 'Add Tenant',
      body:
        '<form class="form" id="tenant-form">' +
        '<label class="field"><span>Full Name</span><input name="name" required maxlength="80"></label>' +
        '<div class="form-grid">' +
        '<label class="field"><span>Mobile Number</span><input name="mobile" type="tel" required maxlength="20"></label>' +
        '<label class="field"><span>Email</span><input name="email" type="email" required maxlength="80"></label>' +
        '</div>' +
        unitField +
        dueField +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">' +
        (editing ? 'Save Changes' : 'Add Tenant') + '</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#tenant-form');

    if (editing) {
      form.elements.name.value = editing.name;
      form.elements.mobile.value = editing.mobile;
      form.elements.email.value = editing.email;
      form.elements.dueDay.value = editing.dueDay === null ? '' : editing.dueDay;
    } else {
      // The move-in date field only appears when the chosen unit has no tenants yet.
      const dueNew = body.querySelector('#due-new');
      const dueExisting = body.querySelector('#due-existing');
      const dueExistingText = body.querySelector('#due-existing-text');
      const dueInput = form.elements.moveInDate;
      const depositNew = body.querySelector('#deposit-new');
      const depositExisting = body.querySelector('#deposit-existing');
      const depositExistingText = body.querySelector('#deposit-existing-text');
      const depositInput = form.elements.depositAmount;
      const now = new Date();
      dueInput.min = Api.toISO(new Date(now.getFullYear() - 1, now.getMonth(), now.getDate()));
      dueInput.max = Api.toISO(new Date(now.getFullYear() + 1, now.getMonth(), now.getDate()));

      function syncDueField() {
        const unit = unitsById[form.elements.unitId.value];
        const hasTenants = Boolean(unit && unit.tenants && unit.tenants.length);
        const isFirst = Boolean(unit) && !hasTenants;

        dueNew.hidden = !isFirst;
        dueInput.required = isFirst;
        dueInput.disabled = !isFirst;      // a disabled field is not sent to the server
        dueExisting.hidden = !hasTenants;
        if (hasTenants) {
          dueExistingText.textContent = 'Every ' + ordinal(unit.dueDay) + ' of the month (next: ' + fmtDate(unit.dueDate) + ')';
        }

        // The 1-month deposit: the first tenant gets the amount (the unit's rent); later tenants just see it.
        const needsDeposit = isFirst && Boolean(unit.requiresDeposit);
        depositNew.hidden = !needsDeposit;
        depositInput.disabled = !needsDeposit;   // a disabled field is not sent to the server
        depositInput.required = needsDeposit;
        if (needsDeposit) depositInput.value = unit.rent;
        const showDeposit = hasTenants && Boolean(unit.requiresDeposit);
        depositExisting.hidden = !showDeposit;
        if (showDeposit) {
          depositExistingText.textContent = depositSummary(true, unit.depositAmount, unit.depositPaidOn);
        }
      }
      form.elements.unitId.addEventListener('change', syncDueField);
      syncDueField();
    }

    bindForm(form, async function () {
      hideFormError(form);
      const data = Object.fromEntries(new FormData(form).entries());
      try {
        if (editing) {
          await Api.updateTenant(tenantId, data);
          toast('Tenant updated.');
        } else {
          const result = await Api.addTenant(data);
          if (result.emailSent === false) {
            toast('Tenant added, but the welcome email could not be sent' + (result.emailError ? ': ' + result.emailError : '.'), 'error');
          } else if (result.emailSent === true) {
            toast('Tenant added. Welcome email sent.');
          } else {
            toast('Tenant added.');
          }
        }
        closeModal();
        if (done) await done();
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  async function openTenantDetails(tenantId, done) {
    const tenant = await Api.getTenant(tenantId);
    if (!tenant) return;

    const body = openModal({
      title: tenant.name,
      body:
        '<div class="detail-grid">' +
        '<div><span class="label">Unit</span><strong>Unit ' + esc(tenant.unitNumber) + '</strong></div>' +
        '<div><span class="label">Payment Status</span>' + badge(tenant.paymentStatus) + '</div>' +
        '<div><span class="label">Mobile Number</span><strong>' + esc(tenant.mobile) + '</strong></div>' +
        '<div><span class="label">Email</span><strong>' + esc(tenant.email) + '</strong></div>' +
        '<div><span class="label">Move-in Date</span><strong>' + fmtDate(tenant.movedInOn) + '</strong></div>' +
        '<div><span class="label">Next Due Date</span><strong>' + fmtDate(tenant.dueDate) + '</strong></div>' +
        '<div><span class="label">Outstanding Balance</span><strong>' + money(tenant.balance) + '</strong></div>' +
        '<div><span class="label">1-Month Deposit</span><strong>' + esc(depositSummary(tenant.depositRequired, tenant.depositAmount, tenant.depositPaidOn)) + '</strong></div>' +
        '</div>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-danger-soft" data-tenant="delete">Delete</button>' +
        '<button type="button" class="btn btn-ghost" data-tenant="edit">Edit</button>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    body.querySelector('[data-tenant="edit"]').addEventListener('click', function () {
      openTenantForm(tenantId, done);
    });

    body.querySelector('[data-tenant="delete"]').addEventListener('click', function () {
      confirmDeleteTenants([tenant], done);
    });
  }

  /* ---- Deleting tenants (one or many) ----
   * Tenants WITHOUT an outstanding balance are confirmed first, in one dialog.
   * Tenants WITH an outstanding balance get a second, separate warning.
   * Each dialog only decides about the tenants it names. */
  function hasOutstanding(t) {
    return t.paymentStatus === 'Overdue' || Number(t.balance) > 0;
  }

  function nameList(tenants) {
    return tenants.map(function (t) { return '<strong>' + esc(t.name) + '</strong>'; }).join(', ');
  }

  function askConfirm(options) {
    return new Promise(function (resolve) {
      confirmDialog(Object.assign({}, options, {
        onConfirm: function () { resolve(true); },
        onCancel: function () { resolve(false); }
      }));
    });
  }

  async function confirmDeleteTenants(tenants, done) {
    if (!tenants || !tenants.length) return;
    const clean = tenants.filter(function (t) { return !hasOutstanding(t); });
    const owing = tenants.filter(hasOutstanding);
    const ids = [];
    const historyNote = 'They will be removed from the tenant list and saved in the unit\'s tenant history.';

    if (clean.length) {
      const ok = await askConfirm({
        title: clean.length > 1 ? 'Delete Tenants' : 'Delete Tenant',
        message: 'Delete ' + nameList(clean) + '? ' + historyNote,
        confirmText: 'Delete',
        danger: true
      });
      if (ok) clean.forEach(function (t) { ids.push(t.id); });
    }

    if (owing.length) {
      const ok = await askConfirm({
        title: 'Outstanding Balance',
        message: nameList(owing) + (owing.length > 1 ? ' have' : ' has') +
          ' an outstanding/unpaid balance. Are you sure you want to delete them? ' + historyNote,
        confirmText: 'Delete Anyway',
        danger: true
      });
      if (ok) owing.forEach(function (t) { ids.push(t.id); });
    }

    if (!ids.length) return;
    try {
      await Api.deleteTenants(ids);
      toast((ids.length > 1 ? ids.length + ' tenants' : 'Tenant') + ' deleted and saved to the unit\'s tenant history.');
      if (done) await done();
    } catch (error) {
      toast(error.message, 'error');
    }
  }

  function initTenants() {
    const list = document.getElementById('tenants-list');
    const bulkBtn = document.getElementById('bulk-delete-tenants');
    const state = { search: '', selected: new Set() };

    function updateBulk() {
      const count = state.selected.size;
      bulkBtn.disabled = count === 0;
      bulkBtn.textContent = count ? 'Delete Selected (' + count + ')' : 'Delete Selected';
      const selectAll = document.getElementById('select-all-tenants');
      if (selectAll) {
        const boxes = list.querySelectorAll('.row-check');
        selectAll.checked = boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.checked; });
      }
    }

    async function render() {
      const all = await Api.getTenants();
      const term = state.search.trim().toLowerCase();
      const allIds = all.map(function (t) { return t.id; });
      state.selected = new Set(Array.from(state.selected).filter(function (id) { return allIds.indexOf(id) !== -1; }));

      const rows = all.filter(function (t) {
        return !term || String(t.name).toLowerCase().indexOf(term) !== -1;
      });

      let content = '';
      if (rows.length) {
        content =
          '<label class="select-all"><input type="checkbox" id="select-all-tenants" aria-label="Select all tenants shown"> Select all</label>' +
          '<div class="list">' + rows.map(function (t) {
            return '<div class="list-item">' +
              '<input type="checkbox" class="row-check" data-id="' + esc(t.id) + '" aria-label="Select ' + esc(t.name) + '"' +
              (state.selected.has(t.id) ? ' checked' : '') + '>' +
              '<button type="button" class="list-row" data-id="' + esc(t.id) + '">' +
              '<span class="avatar" aria-hidden="true">' + esc(String(t.name).charAt(0).toUpperCase()) + '</span>' +
              '<span class="grow">' + esc(t.name) + '</span>' +
              badge(t.paymentStatus) + '</button></div>';
          }).join('') + '</div>';
      } else {
        content = all.length
          ? emptyState('No matching tenants', 'Try a different search.')
          : emptyState('No tenants yet', 'Add a tenant and assign them to a unit.');
      }

      list.innerHTML = content;
      updateBulk();
    }

    list.addEventListener('click', function (e) {
      const row = e.target.closest('.list-row');
      if (row) openTenantDetails(row.dataset.id, render);
    });

    list.addEventListener('change', function (e) {
      const target = e.target;
      if (target.classList.contains('row-check')) {
        if (target.checked) state.selected.add(target.dataset.id);
        else state.selected.delete(target.dataset.id);
        updateBulk();
      } else if (target.id === 'select-all-tenants') {
        list.querySelectorAll('.row-check').forEach(function (box) {
          box.checked = target.checked;
          if (target.checked) state.selected.add(box.dataset.id);
          else state.selected.delete(box.dataset.id);
        });
        updateBulk();
      }
    });

    bulkBtn.addEventListener('click', async function () {
      try {
        // Fetch fresh data so the balance check is current.
        const all = await Api.getTenants();
        const chosen = all.filter(function (t) { return state.selected.has(t.id); });
        await confirmDeleteTenants(chosen, async function () {
          state.selected.clear();
          await render();
        });
      } catch (error) {
        toast(error.message, 'error');
      }
    });

    document.getElementById('add-tenant').addEventListener('click', function () {
      openTenantForm(null, render);
    });

    document.getElementById('tenant-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    render();
  }

  /* ------------------------------------------------------------------
   * Rent & Payments, Payment History
   * ------------------------------------------------------------------ */
  async function openRentForm(unitId, done) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;

    // The edit-rent form changes the rent amount only. The due date is edited from a tenant.
    const body = openModal({
      title: 'Edit Rent \u00b7 ' + unitLabel(unit),
      body:
        '<form class="form" id="rent-form">' +
        '<label class="field"><span>Rent Amount (P)</span><input name="rent" type="number" inputmode="decimal" min="1" max="9999999" step="any" required></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#rent-form');
    form.elements.rent.value = unit.rent;

    bindForm(form, async function () {
      hideFormError(form);
      try {
        await Api.updateRent(unitId, { rent: form.elements.rent.value });
        toast('Rent updated.');
        closeModal();
        if (done) await done();
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  function initPayments() {
    const list = document.getElementById('payments-list');
    const state = { search: '', filter: 'all' };

    async function render() {
      const term = state.search.trim().toLowerCase();
      const allUnits = await Api.getUnits();
      const occupied = allUnits.filter(function (u) { return u.occupancy === 'occupied'; });
      const rows = occupied.filter(function (u) {
        const matchText = !term ||
          String(u.number).toLowerCase().indexOf(term) !== -1 ||
          (u.tenants && u.tenants.some(function (t) { return t.name.toLowerCase().indexOf(term) !== -1; }));
        const matchFilter = state.filter === 'all' || String(u.paymentStatus || '').toLowerCase() === state.filter;
        return matchText && matchFilter;
      });

      if (!rows.length) {
        list.innerHTML = occupied.length
          ? emptyState('No matching units', 'Try a different search or filter.')
          : emptyState('No occupied units', 'Occupied units appear here so you can manage rent and record payments.');
        return;
      }

      list.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Unit</th><th>Tenants</th><th class="num">Rent</th><th>Due Date</th><th>Next Due</th><th class="num">Balance</th><th>Deposit</th><th>Status</th><th></th></tr></thead><tbody>' +
        rows.map(function (u) {
          return '<tr data-id="' + esc(u.id) + '">' +
            '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
            '<td>' + tenantNames(u) + '</td>' +
            '<td class="num">' + money(u.rent) + '</td>' +
            '<td>' + esc(ordinal(u.dueDay)) + '</td>' +
            '<td>' + fmtDate(u.dueDate) + '</td>' +
            '<td class="num">' + money(u.balance) + '</td>' +
            '<td>' + (u.requiresDeposit && u.depositAmount !== null
              ? money(u.depositAmount) + ' ' + badge(u.depositPaidOn ? 'Paid' : 'Unpaid')
              : '<span class="muted">-</span>') + '</td>' +
            '<td>' + badge(u.paymentStatus) + '</td>' +
            '<td class="actions">' +
            (u.paymentStatus === 'Paid'
              ? '<button type="button" class="btn btn-sm btn-soft" disabled>Paid</button>'
              : '<button type="button" class="btn btn-sm btn-primary" data-action="pay">' + (u.lastPaidOn ? 'Mark as Paid' : 'Record Advance') + '</button>') +
            (u.requiresDeposit && u.lastPaidOn && !u.depositPaidOn
              ? ' <button type="button" class="btn btn-sm btn-soft" data-action="deposit">Record Deposit</button>'
              : '') +
            ' <button type="button" class="btn btn-sm btn-ghost" data-action="rent">Edit Rent</button></td></tr>';
        }).join('') +
        '</tbody></table></div>';
    }

    list.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-action]');
      if (!btn || btn.disabled) return;
      const id = btn.closest('tr').dataset.id;
      if (btn.dataset.action === 'view') openUnitDetails(id, render);
      if (btn.dataset.action === 'pay') markPaidFlow(id, render);
      if (btn.dataset.action === 'deposit') recordDepositFlow(id, render);
      if (btn.dataset.action === 'rent') openRentForm(id, render);
    });

    document.getElementById('payment-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    document.getElementById('payment-filter').addEventListener('change', function (e) {
      state.filter = e.target.value;
      render();
    });

    render();
  }

  function initHistory() {
    const list = document.getElementById('history-list');
    const search = document.getElementById('history-search');
    const month = document.getElementById('history-month');

    async function render() {
      const all = await Api.getPayments();
      const term = search.value.trim().toLowerCase();
      const rows = all.filter(function (p) {
        const matchText = !term ||
          String(p.unitNumber).toLowerCase().indexOf(term) !== -1 ||
          String(p.tenants || '').toLowerCase().indexOf(term) !== -1;
        const matchMonth = !month.value || String(p.paidOn || '').slice(0, 7) === month.value;
        return matchText && matchMonth;
      });

      if (!rows.length) {
        list.innerHTML = all.length
          ? emptyState('No matching payments', 'Try a different search or month.')
          : emptyState('No payments yet', 'Payments appear here once a unit is marked as paid.');
        return;
      }

      // Rent and deposits are totalled separately: a deposit is not rent income.
      const rentRows = rows.filter(function (p) { return p.paymentType !== 'deposit'; });
      const depositRows = rows.filter(function (p) { return p.paymentType === 'deposit'; });
      const rentTotal = rentRows.reduce(function (sum, p) { return sum + Number(p.amount); }, 0);
      const depositTotal = depositRows.reduce(function (sum, p) { return sum + Number(p.amount); }, 0);
      list.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Date Paid</th><th>Unit</th><th>Tenants</th><th>Type</th><th>Covered Due Date</th><th class="num">Amount</th></tr></thead><tbody>' +
        rows.map(function (p) {
          return '<tr><td>' + fmtDate(p.paidOn) + '</td><td>Unit ' + esc(p.unitNumber) + '</td><td>' +
            (p.tenants ? esc(p.tenants) : '<span class="muted">No tenant</span>') + '</td><td>' + typeBadge(p.paymentType) + '</td><td>' +
            (p.paymentType === 'deposit' ? '-' : fmtDate(p.dueDate)) + '</td><td class="num">' + money(p.amount) + '</td></tr>';
        }).join('') +
        '</tbody><tfoot><tr><td colspan="5">Total rent (' + rentRows.length + ' payment' + (rentRows.length === 1 ? '' : 's') + ')</td><td class="num">' +
        money(rentTotal) + '</td></tr>' +
        (depositRows.length
          ? '<tr><td colspan="5">Deposits (' + depositRows.length + ')</td><td class="num">' + money(depositTotal) + '</td></tr>'
          : '') +
        '</tfoot></table></div>';
    }

    search.addEventListener('input', render);
    month.addEventListener('change', render);
    document.getElementById('history-clear').addEventListener('click', function () {
      search.value = '';
      month.value = '';
      render();
    });

    render();
  }

  /* ------------------------------------------------------------------
   * Public pages (no login): tenant profile and unit share
   * ------------------------------------------------------------------ */
  function publicToken() {
    return new URLSearchParams(window.location.search).get('t') || '';
  }

  async function initProfile() {
    const root = document.getElementById('profile-root');
    const token = publicToken();
    if (!token) {
      root.innerHTML = '<div class="card">' + emptyState('Link not valid', 'This tenant profile link is incomplete. Please use the link from your email.') + '</div>';
      return;
    }
    root.innerHTML = '<div class="card"><p class="muted">Loading your unit information...</p></div>';

    let profile;
    try {
      profile = await Api.getPublicProfile(token);
    } catch (error) {
      root.innerHTML = '<div class="card">' + emptyState(
        error.status === 404 ? 'Link not valid' : 'Could not load this page',
        error.status === 404
          ? 'This link is not valid or is no longer active. Please contact your landlord.'
          : error.message
      ) + '</div>';
      return;
    }

    const u = profile.unit;
    const tenants = Array.isArray(profile.tenants) ? profile.tenants : [];
    const payments = Array.isArray(profile.payments) ? profile.payments : [];

    root.innerHTML =
      '<section class="profile-hero"><div><h1>Unit ' + esc(u.number) + '</h1><p class="muted">Rent and payment information</p></div>' +
      badge(u.paymentStatus) + '</section>' +
      '<section class="card"><h2 class="section-title">Rent Information</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Rent Amount</span><strong>' + money(u.rent) + '</strong></div>' +
      '<div><span class="label">Rent Schedule</span><strong>Every ' + esc(ordinal(Number(u.dueDay))) + ' of the month</strong></div>' +
      '<div><span class="label">Next Due Date</span><strong>' + fmtDate(u.dueDate) + '</strong></div>' +
      '<div><span class="label">Outstanding Balance</span><strong>' + money(u.balance) + '</strong></div>' +
      (u.requiresDeposit
        ? '<div><span class="label">1-Month Deposit</span><strong>' + esc(depositSummary(true, u.depositAmount, u.depositPaidOn)) + '</strong></div>'
        : '') +
      '</div></section>' +
      '<section class="card"><h2 class="section-title">Tenant Information</h2><div style="margin-top:14px">' +
      (tenants.length
        ? '<ul class="plain-list">' + tenants.map(function (t) {
            return '<li><strong>' + esc(t.name) + '</strong><span>' + esc(t.mobile) + ' &middot; ' + esc(t.email) + '</span></li>';
          }).join('') + '</ul>'
        : '<p class="muted">No tenant information available.</p>') +
      '</div></section>' +
      '<section class="card"><h2 class="section-title">Unit Details</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Floors</span><strong>' + value(u.floors) + '</strong></div>' +
      '<div><span class="label">Bedrooms</span><strong>' + value(u.bedrooms) + '</strong></div>' +
      '<div><span class="label">Bathrooms</span><strong>' + value(u.bathrooms) + '</strong></div>' +
      '<div><span class="label">Sink</span><strong>' + yesNo(u.hasSink) + '</strong></div>' +
      '<div><span class="label">Laundry Area</span><strong>' + yesNo(u.hasLaundry) + '</strong></div></div>' +
      (u.notes ? '<p>' + esc(u.notes) + '</p>' : '') + '</section>' +
      '<section class="card"><h2 class="section-title">Payment History</h2><div style="margin-top:14px">' +
      (payments.length ? paymentsTable(payments) : '<p class="muted">No payments recorded yet.</p>') +
      '</div></section>' +
      '<p class="notice">This page is read-only and always shows the latest information (as of ' +
      fmtDate(profile.generatedOn) +
      '). For updates or questions, please contact your landlord.</p>';
  }

  // Shown to prospective tenants. Only unit information: no tenants, payments or due dates.
  async function initShare() {
    const root = document.getElementById('share-root');
    const token = publicToken();
    if (!token) {
      root.innerHTML = '<div class="card">' + emptyState('Link not valid', 'This unit link is incomplete.') + '</div>';
      return;
    }
    root.innerHTML = '<div class="card"><p class="muted">Loading unit details...</p></div>';

    let unit;
    try {
      unit = await Api.getPublicUnit(token);
    } catch (error) {
      root.innerHTML = '<div class="card">' + emptyState(
        error.status === 404 ? 'Link not valid' : 'Could not load this page',
        error.status === 404 ? 'This link is not valid.' : error.message
      ) + '</div>';
      return;
    }

    root.innerHTML =
      '<section class="profile-hero"><div><h1>Unit ' + esc(unit.number) + '</h1><p class="muted">Unit details</p></div>' +
      badge(unit.occupancy === 'occupied' ? 'Occupied' : 'Vacant') + '</section>' +
      '<section class="card">' + slideshowHTML(unit.images) + '</section>' +
      '<section class="card"><h2 class="section-title">Details</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Monthly Rent</span><strong>' + money(unit.rent) + '</strong></div>' +
      '<div><span class="label">Availability</span><strong>' + (unit.occupancy === 'occupied' ? 'Occupied' : 'Vacant') + '</strong></div>' +
      '<div><span class="label">Floors</span><strong>' + value(unit.floors) + '</strong></div>' +
      '<div><span class="label">Bedrooms</span><strong>' + value(unit.bedrooms) + '</strong></div>' +
      '<div><span class="label">Bathrooms</span><strong>' + value(unit.bathrooms) + '</strong></div>' +
      '<div><span class="label">Sink</span><strong>' + yesNo(unit.hasSink) + '</strong></div>' +
      '<div><span class="label">Laundry Area</span><strong>' + yesNo(unit.hasLaundry) + '</strong></div>' +
      '<div><span class="label">1-Month Deposit</span><strong>' + (unit.requiresDeposit ? 'Required' : 'Not required') + '</strong></div></div>' +
      (unit.notes ? '<div class="detail-section"><h3>Additional Details</h3><p>' + esc(unit.notes) + '</p></div>' : '') +
      '</section>' +
      '<p class="notice">Interested in this unit? Please contact the landlord of AMCK Compound.</p>';
    initSlideshow(root);
  }

  function renderConnectionError(message) {
    const box = document.createElement('div');
    box.className = 'gate';
    box.innerHTML =
      '<div class="gate-card"><div class="gate-icon"></div><h1>AMCK Compound</h1>' +
      '<p class="gate-error" role="alert">' + esc(message) + '</p>' +
      '<button type="button" class="btn btn-primary btn-block" id="retry-btn">Try again</button></div>';
    document.body.classList.add('locked');
    document.body.appendChild(box);
    box.querySelector('#retry-btn').addEventListener('click', function () { window.location.reload(); });
  }

  document.addEventListener('DOMContentLoaded', async function () {
    if (page === 'profile') {
      initProfile();
      return;
    }
    if (page === 'share') {
      initShare();
      return;
    }

    let status;
    try {
      status = await Api.authStatus();
    } catch (error) {
      renderConnectionError(error.message);
      return;
    }

    if (!status.authenticated) {
      renderGate(Boolean(status.setupRequired));
      return;
    }

    renderNav();

    const handlers = {
      dashboard: initDashboard,
      units: initUnits,
      tenants: initTenants,
      payments: initPayments,
      history: initHistory
    };

    if (handlers[page]) handlers[page]();
  });
})();