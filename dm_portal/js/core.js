(function () {
  "use strict";

  async function fetchJson(url, options = {}) {
    const res = await fetch(url, options);
    let data;
    try {
      data = await res.json();
    } catch (e) {
      throw new Error(`Invalid JSON response from ${url}`);
    }

    if (!res.ok) {
      const msg = data?.error || data?.message || `Request failed (${res.status})`;
      throw new Error(msg);
    }

    return data;
  }

  function setStatusById(id, message, type = "") {
    const el = document.getElementById(id);
    if (!el) return;
    el.textContent = message;
    el.className = `status ${type}`.trim();
  }

  // -----------------------------
  // Page Filters (Year + Semester)
  // -----------------------------
  const PAGE_FILTERS_KEY_PREFIX = "dmportal_page_filters_v1:";
  let memoryPageFilters = { year_level: 0, semester: 0 };

  function normalizePageFilters(v) {
    const year_level = Number(v?.year_level || 0);
    const semester = Number(v?.semester || 0);
    return {
      year_level: year_level >= 1 && year_level <= 3 ? year_level : 0,
      semester: semester >= 1 && semester <= 2 ? semester : 0,
    };
  }

  function getPageFiltersStorageKey() {
    return PAGE_FILTERS_KEY_PREFIX + String(window.location.pathname || "");
  }

  function getPageFilters() {
    try {
      const raw = localStorage.getItem(getPageFiltersStorageKey());
      const parsed = raw ? JSON.parse(raw) : {};
      const clean = normalizePageFilters(parsed);
      memoryPageFilters = clean;
      return clean;
    } catch {
      return normalizePageFilters(memoryPageFilters);
    }
  }

  function setPageFilters(next) {
    const clean = normalizePageFilters(next);
    memoryPageFilters = clean;
    try {
      localStorage.setItem(getPageFiltersStorageKey(), JSON.stringify(clean));
    } catch {
      // ignore; memory fallback still works
    }

    window.dispatchEvent(new CustomEvent("dmportal:pageFiltersChanged", { detail: clean }));
    window.dispatchEvent(new CustomEvent("dmportal:globalFiltersChanged", { detail: clean }));
  }

  function getGlobalFilters() {
    return getPageFilters();
  }

  function setGlobalFilters(next) {
    return setPageFilters(next);
  }

  function applyGlobalFiltersToCourses(courses) {
    return applyPageFiltersToCourses(courses);
  }

  function doesItemMatchGlobalFilters(item) {
    return doesItemMatchPageFilters(item);
  }

  function applyPageFiltersToCourses(courses) {
    const { year_level, semester } = getEffectivePageFilters();
    return (courses || []).filter((c) => {
      if (year_level && Number(c.year_level) !== year_level) return false;
      if (semester && Number(c.semester) !== semester) return false;
      return true;
    });
  }

  function doesItemMatchPageFilters(item) {
    const { year_level, semester } = getEffectivePageFilters();
    if (year_level && Number(item?.year_level) !== year_level) return false;
    if (semester && Number(item?.semester) !== semester) return false;
    return true;
  }

  function getEffectivePageFilters() {
    const stored = getPageFilters();

    const yearEl = document.querySelector("[data-page-filter='year']");
    const semEl = document.querySelector("[data-page-filter='semester']");

    const next = { ...stored };

    if (yearEl && yearEl.value !== undefined) {
      const v = String(yearEl.value || "").trim();
      next.year_level = v ? Number(v) : 0;
    }

    if (semEl && semEl.value !== undefined) {
      const v = String(semEl.value || "").trim();
      next.semester = v ? Number(v) : 0;
    }

    return normalizePageFilters(next);
  }

  function initPageFiltersUI({ yearSelectId, semesterSelectId } = {}) {
    const yearSel = yearSelectId ? document.getElementById(yearSelectId) : null;
    const semSel = semesterSelectId ? document.getElementById(semesterSelectId) : null;
    if (!yearSel && !semSel) return;

    if (yearSel) yearSel.dataset.pageFilter = "year";
    if (semSel) semSel.dataset.pageFilter = "semester";
    const current = getPageFilters();
    if (yearSel) yearSel.value = current.year_level ? String(current.year_level) : "";
    if (semSel) semSel.value = current.semester ? String(current.semester) : "";

    function commit() {
      const next = getPageFilters();
      if (yearSel) next.year_level = yearSel.value ? Number(yearSel.value) : 0;
      if (semSel) next.semester = semSel.value ? Number(semSel.value) : 0;
      setPageFilters(next);
    }

    yearSel?.addEventListener("change", commit);
    yearSel?.addEventListener("input", commit);
    semSel?.addEventListener("change", commit);
    semSel?.addEventListener("input", commit);
  }

  function bindEasterEggGlobalShortcut() {
    // Only active on the course dashboard page
    const isIndex = /\/index\.php$/i.test(window.location.pathname) || window.location.pathname === "/";
    const isDashboard = document.body?.classList?.contains("course-dashboard");
    if (!isIndex && !isDashboard) return;

    let buffer = "";
    let timer = null;
    let triggered = false; // prevent double-fire

    function resetTimer() {
      if (timer) window.clearTimeout(timer);
      timer = window.setTimeout(() => { buffer = ""; }, 2000);
    }

    async function triggerEasterEgg() {
      if (triggered) return;
      triggered = true;
      buffer = "";
      try {
        const res = await fetch("php/easter_egg_entry.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          credentials: "same-origin",
          body: JSON.stringify({ code: "700" }),
        });
        if (res.ok) {
          window.location.href = "ablaven.php";
        } else {
          triggered = false; // allow retry if server rejected
        }
      } catch {
        triggered = false;
      }
    }

    // Only listen to keydown - keypress and keyup would triple-fire the same event
    document.addEventListener("keydown", function handleDigitKey(e) {
      // Skip if user is typing in an input/textarea/select
      const tag = document.activeElement?.tagName?.toLowerCase();
      if (tag === "input" || tag === "textarea" || tag === "select") return;

      let digit = null;
      if (/^[0-9]$/.test(e.key)) {
        digit = e.key;
      } else if (e.code?.startsWith("Numpad")) {
        const num = e.code.replace("Numpad", "");
        if (/^[0-9]$/.test(num)) digit = num;
      }
      if (digit === null) return;

      buffer += digit;
      resetTimer();

      if (buffer.endsWith("700")) {
        triggerEasterEgg();
      }
    });

    // Hidden input fallback (no placeholder hint - it's a secret)
    const testInput = document.getElementById("easterEggInput");
    if (testInput) {
      testInput.addEventListener("input", () => {
        const value = String(testInput.value || "").trim();
        if (value === "700") {
          testInput.value = "";
          triggerEasterEgg();
        }
      });
    }
  }

  // Bind after DOM is ready so easterEggInput lookup works
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", bindEasterEggGlobalShortcut);
  } else {
    bindEasterEggGlobalShortcut();
  }

  function initPageTransitions() {
    const prefersReduced = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

    requestAnimationFrame(() => {
      document.body.classList.add("page-transition-ready");
    });

    if (prefersReduced) return;

    function isInternalLink(anchor) {
      if (!anchor || !anchor.href) return false;
      const url = new URL(anchor.href, window.location.href);
      if (url.origin !== window.location.origin) return false;
      return true;
    }

    document.addEventListener("click", (event) => {
      const anchor = event.target.closest("a");
      if (!anchor) return;
      if (anchor.hasAttribute("download")) return;
      if (anchor.target && anchor.target !== "_self") return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (!isInternalLink(anchor)) return;

      const url = new URL(anchor.href, window.location.href);
      if (url.hash && url.pathname === window.location.pathname) return;

      event.preventDefault();
      document.body.classList.add("page-transitioning");
      window.setTimeout(() => {
        window.location.href = url.toString();
      }, 180);
    }, true);
  }

  initPageTransitions();

  // ---------------------------------------------
  // THEME GLITCH TRANSITION
  // Captures the page via a cloned frozen snapshot, then slices + displaces it
  // to create a real content-glitch effect as the theme switches underneath.
  // ---------------------------------------------
  function fireThemeGlitch() {
    if (window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) return;

    const W = window.innerWidth;
    const H = window.innerHeight;
    const DPR = Math.max(1, window.devicePixelRatio || 1);
    const scrollY = window.scrollY || 0;

    // -- 1. Clone the entire page into a frozen screenshot div --
    const snapshot = document.createElement("div");
    snapshot.style.cssText =
      "position:fixed;inset:0;z-index:99998;pointer-events:none;overflow:hidden;" +
      "width:" + W + "px;height:" + H + "px;";

    // Clone body content as a visually frozen layer
    const clone = document.body.cloneNode(true);
    clone.style.cssText =
      "position:absolute;top:" + (-scrollY) + "px;left:0;" +
      "width:" + W + "px;margin:0;pointer-events:none;" +
      "transform-origin:top left;";
    // Remove scripts and canvases from clone (they can't be cloned meaningfully)
    clone.querySelectorAll("script,canvas,video,audio,iframe").forEach(el => el.remove());
    snapshot.appendChild(clone);
    document.body.appendChild(snapshot);

    // -- 2. Canvas on top for RGB echo layers --
    const cv = document.createElement("canvas");
    cv.width  = Math.floor(W * DPR);
    cv.height = Math.floor(H * DPR);
    cv.style.cssText =
      "position:fixed;inset:0;z-index:99999;pointer-events:none;" +
      "width:" + W + "px;height:" + H + "px;";
    document.body.appendChild(cv);
    const ctx = cv.getContext("2d");
    ctx.scale(DPR, DPR);

    // -- 3. Build glitch strip data --
    // Big displaced slices (content displacement)
    const slices = Array.from({ length: 18 }, (_, i) => ({
      y:    Math.random() * H,
      h:    Math.random() * H * 0.12 + 4,
      dx:   (Math.random() - 0.5) * 80,   // how far slice shifts horizontally
      active: Math.random() > 0.3,         // not all active at once
    }));

    const DURATION = 500;
    const start = performance.now();

    // -- 4. Animation loop --
    function frame(now) {
      const t  = Math.min(1, (now - start) / DURATION);

      // Intensity: spike hard at start, decay exponentially
      const intensity = Math.pow(1 - t, 1.8);

      ctx.clearRect(0, 0, W, H);

      // Re-randomise some slices each frame for jitter
      if (Math.random() < 0.6) {
        const s = slices[Math.floor(Math.random() * slices.length)];
        s.y  = Math.random() * H;
        s.h  = Math.random() * H * 0.12 + 4;
        s.dx = (Math.random() - 0.5) * 80;
        s.active = Math.random() > 0.25;
      }

      // -- Apply slice displacement to the snapshot clone --
      // Reset all clip regions first
      clone.style.clip = "";
      clone.style.transform = "";

      // Apply displaced slices via absolutely-positioned cut strips
      // (remove old strips each frame)
      snapshot.querySelectorAll(".glitch-strip").forEach(el => el.remove());

      for (const s of slices) {
        if (!s.active || intensity < 0.05) continue;
        // Clamp displacement by intensity
        const dx = s.dx * intensity;
        if (Math.abs(dx) < 1) continue;

        // Create a strip that shows a shifted slice of the clone
        const strip = document.createElement("div");
        strip.className = "glitch-strip";
        strip.style.cssText =
          "position:absolute;" +
          "top:" + s.y + "px;" +
          "left:0;right:0;" +
          "height:" + s.h + "px;" +
          "overflow:hidden;" +
          "z-index:2;pointer-events:none;";

        const inner = clone.cloneNode(true);
        inner.style.cssText =
          "position:absolute;" +
          "top:" + (-s.y) + "px;" +
          "left:" + dx + "px;" +
          "width:" + W + "px;" +
          "margin:0;pointer-events:none;";
        inner.querySelectorAll("script,canvas,video,audio,iframe").forEach(el => el.remove());
        strip.appendChild(inner);
        snapshot.appendChild(strip);
      }

      // -- Digital corruption overlay --

      // 1. Macro codec blocks - large solid rectangles snapped to a 16px grid (broken codec look)
      const macroCount = Math.floor(intensity * 14) + 2;
      for (let i = 0; i < macroCount; i++) {
        const gx = Math.floor(Math.random() * (W / 16)) * 16;
        const gy = Math.floor(Math.random() * (H / 16)) * 16;
        const gw = (Math.floor(Math.random() * 8) + 1) * 16;
        const gh = (Math.floor(Math.random() * 4) + 1) * 16;
        const roll = Math.random();
        let color;
        if (roll < 0.45) {
          // Near-black corruption
          const v = Math.floor(Math.random() * 25);
          color = "rgba(" + v + "," + v + "," + v + "," + (intensity * 0.92) + ")";
        } else if (roll < 0.65) {
          // Blown-out white
          color = "rgba(255,255,255," + (intensity * 0.60) + ")";
        } else if (roll < 0.82) {
          // Desaturated purple/teal artifact
          const r = Math.floor(Math.random() * 60 + 10);
          const g = Math.floor(Math.random() * 60 + 10);
          const b = Math.floor(Math.random() * 140 + 60);
          color = "rgba(" + r + "," + g + "," + b + "," + (intensity * 0.75) + ")";
        } else {
          // Fully saturated random color - like GPU memory garbage
          color = "rgba(" + Math.floor(Math.random()*256) + "," +
                            Math.floor(Math.random()*256) + "," +
                            Math.floor(Math.random()*256) + "," + (intensity * 0.65) + ")";
        }
        ctx.fillStyle = color;
        ctx.fillRect(gx, gy, gw, gh);
      }

      // 2. Pixel-sort columns - tall narrow strips of wrong solid color (like pixel sorting artifact)
      const sortCount = Math.floor(intensity * 10);
      for (let i = 0; i < sortCount; i++) {
        const sx = Math.random() * W;
        const sw = Math.random() * 6 + 1;
        const sy = Math.random() * H * 0.4;
        const sh = Math.random() * H * 0.6 + H * 0.1;
        const v  = Math.random() < 0.5 ? 0 : 255;
        ctx.fillStyle = "rgba(" + v + "," + v + "," + v + "," + (intensity * 0.80) + ")";
        ctx.fillRect(sx, sy, sw, sh);
      }

      // 3. Bit-flip noise - tiny 1�4px random pixels scattered everywhere
      const noiseCount = Math.floor(intensity * 200);
      for (let i = 0; i < noiseCount; i++) {
        const nx = Math.random() * W;
        const ny = Math.random() * H;
        const ns = Math.random() * 3 + 1;
        const nv = Math.random() < 0.5 ? 255 : 0;
        ctx.fillStyle = "rgba(" + nv + "," + nv + "," + nv + "," + (intensity * 0.90) + ")";
        ctx.fillRect(nx, ny, ns, ns);
      }

      // 4. Full-width horizontal corruption bands - like a hard seek error on a video file
      const bandCount = Math.floor(intensity * 5);
      for (let i = 0; i < bandCount; i++) {
        const by2 = Math.random() * H;
        const bh2 = Math.random() * 6 + 1;
        const bv  = Math.random() < 0.6 ? 0 : 255;
        ctx.fillStyle = "rgba(" + bv + "," + bv + "," + bv + "," + (intensity * 0.95) + ")";
        ctx.fillRect(0, by2, W, bh2);
      }

      // -- Fade out the snapshot as intensity drops --
      snapshot.style.opacity = intensity.toFixed(3);

      if (t < 1) {
        requestAnimationFrame(frame);
      } else {
        snapshot.remove();
        cv.remove();
      }
    }

    requestAnimationFrame(frame);
  }

  function initThemeToggle() {
    const root = document.documentElement;
    const stored = localStorage.getItem("dmportal-theme");
    const prefersLight = window.matchMedia && window.matchMedia("(prefers-color-scheme: light)").matches;
    const initial = stored || (prefersLight ? "light" : "dark");
    root.setAttribute("data-theme", initial);

    const toggle = document.getElementById("themeToggle");
    if (toggle) {
      toggle.innerHTML = initial === "light" ? "\u{1F319}" : "\u2600\uFE0F";
      toggle.addEventListener("click", () => {
        const current = root.getAttribute("data-theme") === "light" ? "light" : "dark";
        const next = current === "light" ? "dark" : "light";
        root.setAttribute("data-theme", next);
        localStorage.setItem("dmportal-theme", next);
        toggle.innerHTML = next === "light" ? "\u{1F319}" : "\u2600\uFE0F";
        window.dispatchEvent(new CustomEvent("dmportal:themeChanged", { detail: { theme: next } }));
        fireThemeGlitch();
      });
    }
  }

  initThemeToggle();

  window.dmportal = window.dmportal || {};
  function escapeHtml(s) {
    return String(s)
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;")
      .replaceAll("'", "&#039;");
  }

  function makeCourseLabel(courseType, subjectCode) {
    const t = String(courseType || "").trim().toUpperCase();
    const code = String(subjectCode || "").trim();
    return code ? `${t} ${code}` : t;
  }

  function parseDoctorIdsCsv(csv) {
    if (!csv) return [];
    return String(csv)
      .split(",")
      .map((x) => x.trim())
      .filter((x) => x !== "" && /^\d+$/.test(x))
      .map((x) => Number(x));
  }

  function formatHours(n) {
    const num = Number(n);
    if (Number.isNaN(num)) return "0.00";
    return num.toFixed(2);
  }

  function formatIsoDateMDY(isoDate) {
    const s = String(isoDate || "").trim();
    if (!s) return "";
    const parts = s.split("-");
    if (parts.length < 3) return s;
    const y = Number(parts[0]);
    const m = Number(parts[1]);
    const d = Number(parts[2]);
    if (!y || !m || !d) return s;
    return `${m}/${d}/${y}`;
  }

  function addDaysIso(isoDate, days) {
    const s = String(isoDate || "").trim();
    if (!s) return "";
    const dt = new Date(`${s}T00:00:00`);
    if (Number.isNaN(dt.getTime())) return "";
    dt.setDate(dt.getDate() + Number(days || 0));
    const m = dt.getMonth() + 1;
    const d = dt.getDate();
    const y = dt.getFullYear();
    return `${m}/${d}/${y}`;
  }

  function formatWeekLabelWithRange(week) {
    const w = week || {};
    const label = String(w.label || `Week ${w.week_id || ""}`).trim();
    const start = formatIsoDateMDY(w.start_date);
    let end = formatIsoDateMDY(w.end_date);
    const startDt = w.start_date ? new Date(`${String(w.start_date).trim()}T00:00:00`) : null;
    let endDt = w.end_date ? new Date(`${String(w.end_date).trim()}T00:00:00`) : null;
    const hasStartDt = !!(startDt && !Number.isNaN(startDt.getTime()));
    const hasEndDt = !!(endDt && !Number.isNaN(endDt.getTime()));
    if (start && !end && w.start_date) {
      end = addDaysIso(w.start_date, 6);
    }
    if (hasStartDt && (!hasEndDt || endDt < startDt)) {
      end = addDaysIso(w.start_date, 6);
    }
    if (start && end) return `${label} (${start} ~ ${end})`;
    if (start) return `${label} (${start})`;
    return label;
  }

  function formatWeekDisplayLabel(week) {
    const w = week || {};
    const base = formatWeekLabelWithRange(w);
    const tags = [];
    if (Number(w.is_prep || 0) === 1) tags.push("prep");
    if (Number(w.is_ramadan || 0) === 1) tags.push("ramadan");
    if (String(w.status || "").toLowerCase() === "active") tags.push("active");
    return tags.length ? `${base} (${tags.join(", ")})` : base;
  }

  window.dmportal.fetchJson = fetchJson;
  window.dmportal.setStatusById = setStatusById;
  window.dmportal.escapeHtml = escapeHtml;
  window.dmportal.makeCourseLabel = makeCourseLabel;
  window.dmportal.parseDoctorIdsCsv = parseDoctorIdsCsv;
  window.dmportal.formatHours = formatHours;
  window.dmportal.formatWeekLabelWithRange = formatWeekLabelWithRange;
  window.dmportal.formatWeekDisplayLabel = formatWeekDisplayLabel;
  window.dmportal.getPageFilters = getPageFilters;
  window.dmportal.setPageFilters = setPageFilters;
  window.dmportal.getGlobalFilters = getGlobalFilters;
  window.dmportal.setGlobalFilters = setGlobalFilters;
  window.dmportal.applyGlobalFiltersToCourses = applyGlobalFiltersToCourses;
  window.dmportal.doesItemMatchGlobalFilters = doesItemMatchGlobalFilters;
  window.dmportal.applyPageFiltersToCourses = applyPageFiltersToCourses;
  window.dmportal.doesItemMatchPageFilters = doesItemMatchPageFilters;
  window.dmportal.getEffectivePageFilters = getEffectivePageFilters;
  window.dmportal.initPageFiltersUI = initPageFiltersUI;

  // -----------------------------
  // TOAST NOTIFICATIONS
  // -----------------------------
  let toastContainer = null;
  let toastCounter = 0;

  function getOrCreateToastContainer() {
    if (!toastContainer) {
      toastContainer = document.createElement("div");
      toastContainer.id = "toastContainer";
      toastContainer.className = "toast-container";
      document.body.appendChild(toastContainer);
    }
    return toastContainer;
  }

  function showToast(message, type = "info", duration = 4000) {
    const container = getOrCreateToastContainer();
    const toastId = ++toastCounter;
    const toast = document.createElement("div");
    toast.className = `toast toast-${type}`;
    toast.dataset.toastId = toastId;
    toast.setAttribute("role", "alert");
    toast.setAttribute("aria-live", "assertive");

    const icon = document.createElement("span");
    icon.className = "toast-icon";
    icon.innerHTML = getToastIcon(type);

    const text = document.createElement("span");
    text.className = "toast-message";
    text.textContent = message;

    const closeBtn = document.createElement("button");
    closeBtn.className = "toast-close";
    closeBtn.setAttribute("aria-label", "Close notification");
    closeBtn.innerHTML = "&times;";
    closeBtn.addEventListener("click", () => removeToast(toast));

    toast.appendChild(icon);
    toast.appendChild(text);
    toast.appendChild(closeBtn);

    container.appendChild(toast);

    // Trigger reflow for animation
    void toast.offsetWidth;
    toast.classList.add("toast-visible");

    // Auto-remove after duration
    if (duration > 0) {
      setTimeout(() => {
        removeToast(toast);
      }, duration);
    }

    return toastId;
  }

  function getToastIcon(type) {
    switch (type) {
      case "success": return "\u2713"; // checkmark
      case "error": return "\u26A0"; // warning sign
      case "info":
      default: return "\u2139"; // info symbol
    }
  }

  function removeToast(toast) {
    toast.classList.remove("toast-visible");
    toast.classList.add("toast-hiding");
    setTimeout(() => {
      toast.remove();
      // Clean up container if empty
      if (toastContainer && toastContainer.children.length === 0) {
        toastContainer.remove();
        toastContainer = null;
      }
    }, 200);
  }

  function showSuccess(message, duration = 4000) {
    return showToast(message, "success", duration);
  }

  function showError(message, duration = 5000) {
    return showToast(message, "error", duration);
  }

  function showInfo(message, duration = 4000) {
    return showToast(message, "info", duration);
  }

  function clearAllToasts() {
    if (toastContainer) {
      toastContainer.innerHTML = "";
      toastContainer = null;
    }
  }

  window.dmportal.showToast = showToast;
  window.dmportal.showSuccess = showSuccess;
  window.dmportal.showError = showError;
  window.dmportal.showInfo = showInfo;
  window.dmportal.clearAllToasts = clearAllToasts;

  // -----------------------------
  // EMPTY STATE RENDERER
  // -----------------------------
  function renderEmptyState(container, options = {}) {
    const {
      icon = "\u{1F4DD}", // default: memo icon
      title = "No data available",
      subtitle = "",
      ctaText = "",
      ctaHref = "",
      ctaOnClick = null,
      className = ""
    } = options;

    const emptyState = document.createElement("div");
    emptyState.className = `empty-state ${className}`;
    emptyState.setAttribute("role", "status");
    emptyState.setAttribute("aria-live", "polite");

    const iconEl = document.createElement("div");
    iconEl.className = "empty-state-icon";
    iconEl.setAttribute("aria-hidden", "true");
    if (icon && icon.trim()) {
      iconEl.textContent = icon;
    } else {
      iconEl.style.display = 'none';
    }

    const titleEl = document.createElement("h3");
    titleEl.className = "empty-state-title";
    titleEl.textContent = title;

    const subtitleEl = document.createElement("p");
    subtitleEl.className = "empty-state-subtitle";
    subtitleEl.textContent = subtitle;

    emptyState.appendChild(iconEl);
    emptyState.appendChild(titleEl);
    emptyState.appendChild(subtitleEl);

    if (ctaText && (ctaHref || ctaOnClick)) {
      const ctaEl = document.createElement("a");
      ctaEl.className = "btn btn-secondary empty-state-cta";
      ctaEl.textContent = ctaText;
      if (ctaHref) {
        ctaEl.href = ctaHref;
      }
      if (ctaOnClick) {
        ctaEl.addEventListener("click", ctaOnClick);
      }
      emptyState.appendChild(ctaEl);
    }

    // Clear container and append empty state
    container.innerHTML = "";
    container.appendChild(emptyState);

    return emptyState;
  }

  function clearEmptyState(container) {
    container.innerHTML = "";
  }

  /**
   * Create a professor/doctor image element with automatic fallback to Default.jpg
   * @param {string} doctorName - The full name of the doctor/professor
   * @param {string} imageFilename - Optional specific filename (if known)
   * @param {string} className - Optional CSS class for the img element
   * @returns {HTMLImageElement} Image element with onerror fallback configured
   */
  function createProfessorImage(doctorName, imageFilename = null, className = "teacher-avatar-img") {
    const img = document.createElement("img");
    img.className = className;
    img.alt = doctorName || "Professor";
    
    const cacheBuster = Date.now();
    
    if (imageFilename) {
      // Use provided filename
      img.src = `images/professors/${encodeURIComponent(imageFilename)}?v=${cacheBuster}`;
    } else {
      // Generate filename from name (fallback behavior)
      const imageName = String(doctorName || "")
        .toLowerCase()
        .trim()
        .replace(/^(dr\.?|prof\.?)\s+/i, "")
        .replace(/\s+/g, "_")
        .replace(/[^a-z0-9_]/g, "");
      img.src = `images/professors/${imageName}.jpg?v=${cacheBuster}`;
    }
    
    // Fallback to Default.jpg if image not found
    img.onerror = function() {
      this.onerror = null; // Prevent infinite loop
      this.src = `images/professors/Default.jpg?v=${cacheBuster}`;
    };
    
    return img;
  }

  window.dmportal.renderEmptyState = renderEmptyState;
  window.dmportal.clearEmptyState = clearEmptyState;
  window.dmportal.createProfessorImage = createProfessorImage;
})();

  // -----------------------------
  // STYLED CONFIRM DIALOGS
  // -----------------------------
  function showConfirm(message, options = {}) {
    return new Promise((resolve) => {
      const title = options.title || "Confirm";
      const confirmText = options.confirmText || "Confirm";
      const cancelText = options.cancelText || "Cancel";
      const type = options.type || "warning"; // warning, danger, info

      const modal = document.createElement("div");
      modal.className = "modal open";
      modal.setAttribute("aria-hidden", "false");
      modal.style.zIndex = "10000";

      const typeIcons = {
        warning: '<svg viewBox="0 0 24 24" width="44" height="44" style="color:#f59e0b;"><path fill="currentColor" d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>',
        danger: '<svg viewBox="0 0 24 24" width="44" height="44" style="color:#ef4444;"><path fill="currentColor" d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>',
        info: '<svg viewBox="0 0 24 24" width="44" height="44" style="color:#3b82f6;"><path fill="currentColor" d="M13 9h-2V7h2m0 10h-2v-6h2m-1-9A10 10 0 0 0 2 12a10 10 0 0 0 10 10 10 10 0 0 0 10-10A10 10 0 0 0 12 2z"/></svg>'
      };

      modal.innerHTML = `
        <div class="modal-backdrop" data-confirm-cancel></div>
        <div class="modal-card" role="dialog" aria-modal="true" style="max-width:480px;">
          <div class="modal-header">
            <h3>${window.dmportal.escapeHtml(title)}</h3>
          </div>
          <div class="modal-body" style="padding:24px; text-align:center;">
            <div style="margin-bottom:14px;">
              ${typeIcons[type] || typeIcons.warning}
            </div>
            <p style="font-size:0.98rem; color:var(--muted); margin:0; line-height:1.6;">${window.dmportal.escapeHtml(message)}</p>
          </div>
          <div class="modal-actions">
            <button class="btn btn-secondary" type="button" data-confirm-cancel>${window.dmportal.escapeHtml(cancelText)}</button>
            <button class="btn ${type === 'danger' ? 'btn-danger' : 'btn-primary'}" type="button" data-confirm-ok>${window.dmportal.escapeHtml(confirmText)}</button>
          </div>
        </div>
      `;

      document.body.appendChild(modal);

      const closeModal = (result) => {
        modal.classList.remove("open");
        modal.setAttribute("aria-hidden", "true");
        setTimeout(() => modal.remove(), 200);
        resolve(result);
      };

      modal.querySelector("[data-confirm-ok]").addEventListener("click", () => closeModal(true));
      modal.querySelectorAll("[data-confirm-cancel]").forEach((el) => {
        el.addEventListener("click", () => closeModal(false));
      });

      // ESC key to cancel
      const escHandler = (e) => {
        if (e.key === "Escape") {
          closeModal(false);
          document.removeEventListener("keydown", escHandler);
        }
      };
      document.addEventListener("keydown", escHandler);
    });
  }

  window.dmportal.showConfirm = showConfirm;

  // -----------------------------
  // DELETE CONFIRMATION MODAL (Styled)
  // -----------------------------
  function showDeleteConfirm(options = {}) {
    return new Promise((resolve) => {
      const {
        title = "Delete Item",
        itemName = "",
        itemType = "item",
        message = "",
        warnings = [],
        confirmText = "Delete",
        cancelText = "Cancel"
      } = options;

      const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
      let modal = document.getElementById("globalDeleteConfirmModal");
      
      if (!modal) {
        modal = document.createElement("div");
        modal.id = "globalDeleteConfirmModal";
        modal.className = "modal";
        modal.setAttribute("aria-hidden", "true");
        document.body.appendChild(modal);
      }

      // Build warnings list HTML
      let warningsHtml = '';
      if (warnings && warnings.length > 0) {
        warningsHtml = `
          <div style="padding: 16px; background: var(--surface-2); border-left: 4px solid var(--danger); border-radius: 8px; margin-bottom: 20px;">
            <div style="font-weight: 700; color: var(--danger); margin-bottom: 10px; display: flex; align-items: center; gap: 8px;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none">
                <path d="M12 9v4m0 4h.01M12 3a9 9 0 100 18 9 9 0 000-18z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
              <span>The following will be permanently deleted:</span>
            </div>
            <ul style="margin: 0; padding-left: 20px; font-size: 0.9rem; line-height: 1.8; color: var(--text);">
              ${warnings.map(w => `<li>${escapeHtml(w)}</li>`).join('')}
            </ul>
          </div>
        `;
      }

      modal.innerHTML = `
        <div class="modal-backdrop"></div>
        <div class="modal-card" role="dialog" aria-modal="true" style="max-width: 600px;">
          <div class="modal-header" style="border-bottom: 2px solid var(--danger);">
            <div style="display: flex; align-items: center; gap: 12px;">
              <div style="width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; background: rgba(var(--danger-rgb), 0.15); border-radius: 10px;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" style="color: var(--danger);">
                  <path d="M12 9v4m0 4h.01M12 3a9 9 0 100 18 9 9 0 000-18z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
              </div>
              <div>
                <h3 style="margin: 0; color: var(--danger); font-size: 1.25rem;">${escapeHtml(title)}</h3>
                <div style="font-size: 0.85rem; color: var(--muted); margin-top: 2px;">This action cannot be undone</div>
              </div>
            </div>
          </div>

          <div class="modal-body">
            ${itemName ? `
              <div style="padding: 16px 20px; background: rgba(var(--danger-rgb), 0.08); border: 2px solid rgba(var(--danger-rgb), 0.3); border-radius: 12px; margin-bottom: 20px;">
                <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" style="color: var(--danger);">
                    <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                  </svg>
                  <div style="font-size: 1.15rem; font-weight: 700; color: var(--danger);">${escapeHtml(itemName)}</div>
                </div>
                <div style="font-size: 0.85rem; color: var(--text); line-height: 1.5;">
                  You are about to <strong>permanently delete</strong> this ${escapeHtml(itemType)}.
                </div>
              </div>
            ` : ''}

            ${message ? `
              <div style="padding: 14px 16px; background: var(--surface-2); border-radius: 8px; margin-bottom: 16px;">
                <div style="font-size: 0.95rem; color: var(--text); line-height: 1.6;">
                  ${escapeHtml(message)}
                </div>
              </div>
            ` : ''}

            ${warningsHtml}

            <div style="padding: 12px 16px; background: rgba(var(--danger-rgb), 0.06); border: 1px solid rgba(var(--danger-rgb), 0.2); border-radius: 8px; text-align: center;">
              <div style="font-size: 0.9rem; color: var(--text); font-weight: 600;">
                ⚠️ This action <strong>CANNOT</strong> be undone!
              </div>
            </div>
          </div>

          <div class="modal-actions" style="display: flex; gap: 10px; justify-content: flex-end;">
            <button id="deleteConfirmCancelBtn" class="btn btn-secondary" type="button">${escapeHtml(cancelText)}</button>
            <button id="deleteConfirmBtn" class="btn btn-danger" type="button" style="min-width: 120px;">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" style="vertical-align: middle; margin-right: 6px;">
                <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
              ${escapeHtml(confirmText)}
            </button>
          </div>
        </div>
      `;

      modal.classList.add("open");
      modal.setAttribute("aria-hidden", "false");

      const confirmBtn = document.getElementById("deleteConfirmBtn");
      const cancelBtn = document.getElementById("deleteConfirmCancelBtn");
      const backdrop = modal.querySelector(".modal-backdrop");

      function closeModal(confirmed) {
        modal.classList.remove("open");
        modal.setAttribute("aria-hidden", "true");
        confirmBtn?.removeEventListener("click", handleConfirm);
        cancelBtn?.removeEventListener("click", handleCancel);
        backdrop?.removeEventListener("click", handleCancel);
        document.removeEventListener("keydown", handleEscape);
        resolve(confirmed);
      }

      function handleConfirm() {
        closeModal(true);
      }

      function handleCancel() {
        closeModal(false);
      }

      function handleEscape(e) {
        if (e.key === "Escape") {
          closeModal(false);
        }
      }

      confirmBtn?.addEventListener("click", handleConfirm);
      cancelBtn?.addEventListener("click", handleCancel);
      backdrop?.addEventListener("click", handleCancel);
      document.addEventListener("keydown", handleEscape);
    });
  }

  window.dmportal.showDeleteConfirm = showDeleteConfirm;

  // -----------------------------
  // RELATIVE TIMESTAMPS
  // -----------------------------
  function formatRelativeTime(date) {
    const now = new Date();
    const target = new Date(date);
    const diffMs = now - target;
    const diffSec = Math.floor(diffMs / 1000);
    const diffMin = Math.floor(diffSec / 60);
    const diffHour = Math.floor(diffMin / 60);
    const diffDay = Math.floor(diffHour / 24);
    const diffWeek = Math.floor(diffDay / 7);
    const diffMonth = Math.floor(diffDay / 30);
    const diffYear = Math.floor(diffDay / 365);

    if (diffSec < 60) return "just now";
    if (diffMin < 60) return `${diffMin} minute${diffMin !== 1 ? 's' : ''} ago`;
    if (diffHour < 24) return `${diffHour} hour${diffHour !== 1 ? 's' : ''} ago`;
    if (diffDay < 7) return `${diffDay} day${diffDay !== 1 ? 's' : ''} ago`;
    if (diffWeek < 4) return `${diffWeek} week${diffWeek !== 1 ? 's' : ''} ago`;
    if (diffMonth < 12) return `${diffMonth} month${diffMonth !== 1 ? 's' : ''} ago`;
    return `${diffYear} year${diffYear !== 1 ? 's' : ''} ago`;
  }

  function formatFullDateTime(date) {
    const d = new Date(date);
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const month = months[d.getMonth()];
    const day = d.getDate();
    const year = d.getFullYear();
    const hours = d.getHours();
    const minutes = d.getMinutes().toString().padStart(2, '0');
    const ampm = hours >= 12 ? 'PM' : 'AM';
    const hour12 = hours % 12 || 12;
    return `${month} ${day}, ${year} ${hour12}:${minutes} ${ampm}`;
  }

  function createRelativeTimestamp(date) {
    const span = document.createElement("span");
    span.className = "relative-timestamp";
    span.textContent = formatRelativeTime(date);
    span.title = formatFullDateTime(date);
    span.style.cursor = "help";
    return span;
  }

  window.dmportal.formatRelativeTime = formatRelativeTime;
  window.dmportal.formatFullDateTime = formatFullDateTime;
  window.dmportal.createRelativeTimestamp = createRelativeTimestamp;

  // -----------------------------
  // KEYBOARD SHORTCUTS
  // -----------------------------
  let globalKeyboardShortcuts = {};

  function registerShortcut(key, callback, options = {}) {
    const modifiers = {
      ctrl: options.ctrl || false,
      alt: options.alt || false,
      shift: options.shift || false
    };
    const shortcutKey = `${modifiers.ctrl ? 'ctrl+' : ''}${modifiers.alt ? 'alt+' : ''}${modifiers.shift ? 'shift+' : ''}${key.toLowerCase()}`;
    globalKeyboardShortcuts[shortcutKey] = callback;
  }

  function unregisterShortcut(key, options = {}) {
    const modifiers = {
      ctrl: options.ctrl || false,
      alt: options.alt || false,
      shift: options.shift || false
    };
    const shortcutKey = `${modifiers.ctrl ? 'ctrl+' : ''}${modifiers.alt ? 'alt+' : ''}${modifiers.shift ? 'shift+' : ''}${key.toLowerCase()}`;
    delete globalKeyboardShortcuts[shortcutKey];
  }

  document.addEventListener("keydown", (e) => {
    // Don't trigger shortcuts when typing in inputs/textareas
    if (e.target.matches("input, textarea, select, [contenteditable]")) {
      // Except for ESC key
      if (e.key !== "Escape") return;
    }

    const key = e.key.toLowerCase();
    const shortcutKey = `${e.ctrlKey || e.metaKey ? 'ctrl+' : ''}${e.altKey ? 'alt+' : ''}${e.shiftKey ? 'shift+' : ''}${key}`;

    if (globalKeyboardShortcuts[shortcutKey]) {
      e.preventDefault();
      globalKeyboardShortcuts[shortcutKey](e);
    }
  });

  // Global shortcuts
  registerShortcut("escape", () => {
    // Close topmost modal
    const modals = document.querySelectorAll(".modal.open");
    if (modals.length > 0) {
      const topModal = modals[modals.length - 1];
      const closeBtn = topModal.querySelector("[data-close], [data-modal-close], .modal-overlay");
      if (closeBtn) closeBtn.click();
    }
  });

  window.dmportal.registerShortcut = registerShortcut;
  window.dmportal.unregisterShortcut = unregisterShortcut;


  function initMobileScheduleDaySwitcher() {
    const wraps = document.querySelectorAll('.schedule-wrap');
    const jsDay = new Date().getDay(); // 0 = Sun ... 4 = Thu, 5/6 = Fri/Sat -> default Sun (1)
    const defaultCol = (jsDay >= 0 && jsDay <= 4) ? String(jsDay + 1) : '1';
    const dayLabels = [
      { val: '1', label: 'Sun' },
      { val: '2', label: 'Mon' },
      { val: '3', label: 'Tue' },
      { val: '4', label: 'Wed' },
      { val: '5', label: 'Thu' },
      { val: 'all', label: 'Full Week' },
    ];

    wraps.forEach((wrap) => {
      const table = wrap.querySelector(':scope > table.schedule-grid:not(.data-table):not(.eval-grades-table)');
      if (!table) return;
      const ths = table.querySelectorAll(':scope > thead th');
      if (ths.length !== 6) return;
      if (wrap.dataset.daySwitcherBound === '1') return;
      wrap.dataset.daySwitcherBound = '1';

      table.classList.add('mobile-day-table');
      if (!table.getAttribute('data-mobile-day')) {
        table.setAttribute('data-mobile-day', defaultCol);
      }

      const bar = document.createElement('div');
      bar.className = 'mobile-day-switcher';
      bar.setAttribute('role', 'tablist');
      bar.setAttribute('aria-label', 'Select schedule day on mobile');

      const syncActive = (val) => {
        table.setAttribute('data-mobile-day', val);
        bar.querySelectorAll('.mobile-day-pill').forEach((btn) => {
          const active = btn.dataset.dayVal === val;
          btn.classList.toggle('active', active);
          btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
      };

      dayLabels.forEach(({ val, label }) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'mobile-day-pill';
        btn.dataset.dayVal = val;
        btn.setAttribute('role', 'tab');
        btn.textContent = label;
        btn.addEventListener('click', () => {
          syncActive(val);
        });
        bar.appendChild(btn);
      });

      syncActive(table.getAttribute('data-mobile-day') || defaultCol);
      wrap.parentNode?.insertBefore(bar, wrap);
    });
  }

  // -----------------------------
  // SWIPEABLE SCHEDULE GRID (MOBILE)
  // -----------------------------
  function initSwipeableSchedules() {
    initMobileScheduleDaySwitcher();
    const scheduleWraps = document.querySelectorAll('.schedule-wrap');
    
    scheduleWraps.forEach(wrap => {
      if (wrap.dataset.swipeBound === '1') return;
      wrap.dataset.swipeBound = '1';
      let scrollTimeout;
      
      wrap.addEventListener('scroll', () => {
        clearTimeout(scrollTimeout);
        scrollTimeout = setTimeout(() => {
          const isScrolledToEnd = wrap.scrollLeft + wrap.clientWidth >= wrap.scrollWidth - 10;
          if (isScrolledToEnd) {
            wrap.classList.add('scrolled-to-end');
          } else {
            wrap.classList.remove('scrolled-to-end');
          }
        }, 100);
      }, { passive: true });

      const isScrolledToEnd = wrap.scrollLeft + wrap.clientWidth >= wrap.scrollWidth - 10;
      if (isScrolledToEnd) {
        wrap.classList.add('scrolled-to-end');
      }
    });
  }

  // Initialize on page load
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSwipeableSchedules);
  } else {
    initSwipeableSchedules();
  }

  // Re-initialize when new content is loaded (e.g., after AJAX)
  window.addEventListener('dmportal:contentLoaded', initSwipeableSchedules);

  window.dmportal.initSwipeableSchedules = initSwipeableSchedules;
  window.dmportal.initMobileScheduleDaySwitcher = initMobileScheduleDaySwitcher;

