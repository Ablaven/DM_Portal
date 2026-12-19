(function () {
  if (window.__platformCsrfInstalled) return;
  window.__platformCsrfInstalled = true;

  function getCsrfToken() {
    if (window.PLATFORM_CSRF_TOKEN) return String(window.PLATFORM_CSRF_TOKEN);
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? String(meta.getAttribute('content') || '') : '';
  }

  function isSameOriginUrl(input) {
    try {
      const urlStr = typeof input === 'string' ? input : (input && input.url ? input.url : '');
      if (!urlStr) return true;
      const u = new URL(urlStr, window.location.href);
      return u.origin === window.location.origin;
    } catch {
      return true;
    }
  }

  // Shared HTML escape helper for all portal JS modules
  window.esc = window.esc || function (val) {
    return String(val ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  };

  // Wrap window.fetch to attach X-CSRF-Token on same-origin state-changing requests
  const origFetch = window.fetch.bind(window);
  window.fetch = function (input, init) {
    const opts = Object.assign({}, init || {});
    const method = String(opts.method || (input && input.method) || 'GET').toUpperCase();
    if (method !== 'GET' && method !== 'HEAD' && method !== 'OPTIONS' && isSameOriginUrl(input)) {
      const token = getCsrfToken();
      if (token) {
        const headers = new Headers(opts.headers || (input instanceof Request ? input.headers : undefined) || {});
        if (!headers.has('X-CSRF-Token')) {
          headers.set('X-CSRF-Token', token);
        }
        opts.headers = headers;
      }
      if (!opts.credentials) {
        opts.credentials = 'same-origin';
      }
    }
    return origFetch(input, opts);
  };

  // Wrap XMLHttpRequest for any legacy XHR callers
  const origOpen = XMLHttpRequest.prototype.open;
  const origSend = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (method, url) {
    this.__csrfMethod = String(method || 'GET').toUpperCase();
    this.__csrfUrl = String(url || '');
    return origOpen.apply(this, arguments);
  };
  XMLHttpRequest.prototype.send = function () {
    if (this.__csrfMethod && !['GET', 'HEAD', 'OPTIONS'].includes(this.__csrfMethod) && isSameOriginUrl(this.__csrfUrl)) {
      const token = getCsrfToken();
      if (token) {
        try {
          this.setRequestHeader('X-CSRF-Token', token);
        } catch {}
      }
    }
    return origSend.apply(this, arguments);
  };

  // Inject hidden csrf_token input into same-origin POST forms
  function injectForms() {
    const token = getCsrfToken();
    if (!token) return;
    document.querySelectorAll('form').forEach(function (form) {
      const m = String(form.getAttribute('method') || 'GET').toUpperCase();
      if (m !== 'POST') return;
      if (!form.querySelector('input[name="csrf_token"]')) {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'csrf_token';
        inp.value = token;
        form.appendChild(inp);
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', injectForms);
  } else {
    injectForms();
  }

  window.addEventListener('pageshow', function (event) {
    if (event && event.persisted) {
      window.location.reload();
    }
  });
})();
