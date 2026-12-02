(function () {
  "use strict";

  const { fetchJson, setStatusById, escapeHtml, makeCourseLabel, parseDoctorIdsCsv, formatHours, applyPageFiltersToCourses, doesItemMatchGlobalFilters, getGlobalFilters, setGlobalFilters, initPageFiltersUI, buildMailtoHref, buildDoctorScheduleGreetingText, buildDoctorScheduleExportUrl, triggerBackgroundDownload, normalizePhoneForWhatsApp, buildWhatsAppSendUrl, formatWeekLabelWithRange, formatWeekDisplayLabel } = window.dmportal || {};

  // Week starts Sunday (Sun–Thu). Weekend Fri/Sat are not scheduled.
  const DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu"];
  const SLOTS = [1, 2, 3, 4, 5];
  const SLOT_HOURS = 1.5;
  const SLOT_TIMES = {
    1: "8:30 AM•10:00 AM",
    2: "10:10 AM•11:30 AM",
    3: "11:40 AM•1:00 PM",
    4: "1:10 PM•2:40 PM",
    5: "2:50 PM•4:20 PM",
  };

  const STUDENT_SCHEDULE_DAYS = DAYS;

  function slotLabel(slot) {
  const t = SLOT_TIMES[slot] || "";
  // Cleaner label than "#1 (...)" (also looks better in exports/screenshots).
  return t ? `Slot ${slot} • ${t}` : `Slot ${slot}`;
  }


  let state = {
  doctors: [],
  courses: [],
  weeks: [],
  activeWeekId: null,
  activeDoctorId: null,
  adminDoctorsWeekId: null,
  scheduleGrid: {}, // grid[day][slot] = course
  cancellations: {}, // cancellations[day] = reason
  slotCancellations: {}, // slotCancellations[day][slot] = reason
  unavailability: [], // list of ranges
  availabilityMap: {},
  };

  let lastBuilderAutoFilterNote = null;

  function maybeAutoSetBuilderFiltersForDoctor(doctorId) {
    // Find the doctor's most common Year/Sem from their assigned courses and auto-switch filters.
    const did = Number(doctorId || 0);
    if (!did || !state.courses?.length) return;
    const doctorCourses = state.courses.filter((c) => {
      const ids = parseDoctorIdsCsv(c?.doctor_ids);
      if (ids.length) return ids.includes(did);
      return Number(c?.doctor_id || 0) === did;
    });
    if (!doctorCourses.length) return;
    // Tally year/sem combinations
    const tally = {};
    for (const c of doctorCourses) {
      const key = `${c.year_level}:${c.semester}`;
      tally[key] = (tally[key] || 0) + 1;
    }
    const best = Object.entries(tally).sort((a, b) => b[1] - a[1])[0];
    if (!best) return;
    const [year_level, semester] = best[0].split(':').map(Number);
    const current = getGlobalFilters ? getGlobalFilters() : {};
    if (current.year_level === year_level && current.semester === semester) return;
    if (setGlobalFilters) setGlobalFilters({ year_level, semester });
    lastBuilderAutoFilterNote = { doctor_id: did, year_level, semester, at: Date.now() };
  }

  function getWeekLabel(weekId) {
  const w = (state.weeks || []).find((x) => String(x.week_id) === String(weekId));
  return String(w?.label || "").trim();
  }

  function renderDoctorsSelect() {
  const select = document.getElementById("doctorSelect");
  if (!select) return;

  select.innerHTML = "";

  if (state.doctors.length === 0) {
    const opt = document.createElement("option");
    opt.value = "";
    opt.textContent = "No doctors found";
    select.appendChild(opt);
    select.disabled = true;
    return;
  }

  select.disabled = false;
  const placeholder = document.createElement("option");
  placeholder.value = "";
  placeholder.textContent = "Select a doctor";
  select.appendChild(placeholder);

  for (const d of state.doctors) {
    const opt = document.createElement("option");
    opt.value = String(d.doctor_id);
    opt.textContent = d.full_name;
    select.appendChild(opt);
  }

  if (state.activeDoctorId) {
    select.value = String(state.activeDoctorId);
  }
  }

  function renderDoctorHoursCard(doctor) {
    const totals = doctor.totals || {};
    const totalT = Number(totals.total_hours || 0);
    const assignedT = Number(totals.assigned_hours || 0);
    const doneT = Number(totals.done_hours || 0);
    const remT = totalT - doneT; // Remaining = Total - Done
    const pct = totalT > 0 ? Math.max(0, Math.min(100, (doneT / totalT) * 100)) : 0;

    const courseRows = (doctor.courses || [])
      .filter((course) => {
        const total = Number(course.total_hours || 0);
        const done = Number(course.done_hours || 0);
        return total - done > 0; // Show if remaining > 0
      })
      .map((course) => {
        const total = Number(course.total_hours || 0);
        const assigned = Number(course.assigned_hours || 0);
        const done = Number(course.done_hours || 0);
        const rem = total - done;
        const title = String(course.course_name || "(Unnamed course)");
        const metaParts = [];
        if (course.program) metaParts.push(course.program);
        if (course.subject_code) metaParts.push(course.subject_code);
        if (course.year_level) metaParts.push(`Year ${course.year_level}`);
        if (course.semester) metaParts.push(`Sem ${course.semester}`);
        const meta = metaParts.length ? metaParts.join(" • ") : "";

        return `
          <div class="course-progress-item subject-progress-item">
            <div class="course-progress-top">
              <div>
                <div class="course-progress-title">${escapeHtml(title)}</div>
                <div class="course-progress-meta">${escapeHtml(meta)}</div>
              </div>
              <span class="muted">${formatHours(done)}h / ${formatHours(total)}h</span>
            </div>
            <div class="course-progress-bar" aria-label="Course progress"><div class="course-progress-fill-assigned" style="width:${total > 0 ? ((assigned / total) * 100).toFixed(2) : 0}%"></div><div class="course-progress-fill" style="width:${total > 0 ? ((done / total) * 100).toFixed(2) : 0}%"></div></div>
            <div class="course-progress-legend" style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
              <span class="badge" style="background:var(--surface-2);">Total: ${formatHours(total)}h</span>
              <span class="badge" style="background:transparent; border:1px solid #6366f1; color:#6366f1;">Assigned: ${formatHours(assigned)}h</span>
              <span class="badge badge-success">Done: ${formatHours(done)}h</span>
              <span class="badge badge-danger">Remaining: ${formatHours(rem)}h</span>
              <span class="muted">${total > 0 ? Math.round((done / total) * 100) : 0}%</span>
            </div>
          </div>
        `;
      })
      .join("");

    return `
      <div class="course-progress-item doctor-progress-item" style="margin-bottom:18px;">
        <div class="course-progress-top">
          <div>
            <div class="course-progress-title">${escapeHtml(doctor.full_name || "")}</div>
            <div class="course-progress-meta">Doctor ID: ${escapeHtml(doctor.doctor_id)} • ${doctor.courses?.length || 0} courses</div>
          </div>
          <span class="muted">${formatHours(doneT)}h / ${formatHours(totalT)}h</span>
        </div>
        <div class="course-progress-bar" aria-label="Doctor progress"><div class="course-progress-fill-assigned" style="width:${totalT > 0 ? ((assignedT / totalT) * 100).toFixed(2) : 0}%"></div><div class="course-progress-fill" style="width:${pct.toFixed(2)}%"></div></div>
        <div class="course-progress-legend" style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
          <span class="badge" style="background:var(--surface-2);">Total: ${formatHours(totalT)}h</span>
          <span class="badge" style="background:transparent; border:1px solid #6366f1; color:#6366f1;">Assigned: ${formatHours(assignedT)}h</span>
          <span class="badge badge-success">Done: ${formatHours(doneT)}h</span>
          <span class="badge badge-danger">Remaining: ${formatHours(remT)}h</span>
          <span class="muted">${pct.toFixed(0)}%</span>
        </div>
        <div class="hours-report-courses">${courseRows}</div>
      </div>
    `;
  }

  async function loadHoursRemainingPanel() {
    const status = document.getElementById("scheduleHoursStatus");
    const list = document.getElementById("scheduleHoursList");
    if (!status || !list) return;

    function setStatus(msg, type) {
      status.textContent = msg || "";
      status.classList.remove("success", "error");
      if (type) status.classList.add(type);
    }

    setStatus("Loading...");
    try {
      const filters = getGlobalFilters ? getGlobalFilters() : {};
      const qs = new URLSearchParams();
      if (filters?.year_level) qs.set("year_level", String(filters.year_level));
      if (filters?.semester) qs.set("semester", String(filters.semester));
      const url = "php/get_hours_report.php" + (qs.toString() ? `?${qs.toString()}` : "");
      const payload = await fetchJson(url);
      if (!payload?.success) throw new Error(payload?.error || "Failed to load hours report.");
      const doctors = payload?.data?.doctors || [];
      const ordered = doctors
        .map((doc) => ({
          ...doc,
          remaining: (Number(doc?.totals?.total_hours || 0) - Number(doc?.totals?.done_hours || 0)),
        }))
        .filter((doc) => doc.remaining > 0)
        .sort((a, b) => b.remaining - a.remaining);

      if (!ordered.length) {
        list.innerHTML = '<div class="muted">No doctors with remaining hours found.</div>';
        setStatus("");
        return;
      }

      list.innerHTML = ordered.map(renderDoctorHoursCard).join("");
      setStatus("");
    } catch (err) {
      list.innerHTML = '<div class="muted">Unable to load hours report.</div>';
      setStatus(err.message || "Failed to load hours report.", "error");
    }
  }

  function renderCoursesSidebar() {
  const list = document.getElementById("coursesList");
  if (!list) return;

  // Zero-hour courses may have 0 remaining hours by design - include them regardless.
  // We treat either:
  // - course_type === "ZH" (explicit zero-hour type), OR
  // - total_hours === 0 (legacy/explicit 0-hour course)
  const filtered = getFilteredCoursesForUI().filter((course) => {
    const type = String(course?.course_type || "").toUpperCase();
    const remaining = Number(course?.remaining_hours ?? 0);
    const total = Number(course?.total_hours ?? 0);
    const isZeroHour = type === "ZH" || (Number.isFinite(total) && total === 0);
    return isZeroHour || remaining > 0;
  });
  if (!filtered.length) {
    list.innerHTML = `<div class="muted">No courses found for the selected filters.</div>`;
    return;
  }

  list.innerHTML = "";
  for (const c of filtered) {
    const item = document.createElement("div");
    item.className = "course-item";

    const top = document.createElement("div");
    top.className = "course-top";

    const left = document.createElement("div");
    left.innerHTML = `
      <div>
        <div class="muted" style="font-size:0.85rem; margin-top:2px;">${escapeHtml(c.program)}</div>
        <div class="muted" style="font-size:0.85rem; margin-top:2px;">Year ${escapeHtml(c.year_level)} • Sem ${escapeHtml(c.semester)}</div>
        <div style="display:flex; gap:8px; align-items:flex-start; flex-wrap:wrap; margin-top:4px;">
          <span class="pill">${escapeHtml(makeCourseLabel(c.course_type, c.subject_code))}</span>
          <div><strong>${escapeHtml(c.course_name)}</strong></div>
        </div>
      </div>
    `;

    const badge = document.createElement("span");
    badge.className = "badge badge-hours";
    {
      const type = String(c.course_type || "").toUpperCase();
      const remaining = Number(c?.remaining_hours ?? 0);
      const total = Number(c?.total_hours ?? 0);
      const isZeroHour = type === "ZH" || (Number.isFinite(total) && total === 0);
      badge.textContent = type === "ZH" ? "ZH" : (isZeroHour ? "0h" : `${formatHours(remaining)}h`);
    }

    top.appendChild(left);
    top.appendChild(badge);
    item.appendChild(top);
    list.appendChild(item);
  }
  }

  function setHiddenCourseId(v) {
  const hid = document.getElementById("modal_course_id");
  if (hid) hid.value = v ? String(v) : "";
  }

  function getHiddenCourseId() {
  return document.getElementById("modal_course_id")?.value || "";
  }

  function courseDisplayLine(c) {
  // Requested layout:
  // 1) Program
  // 2) Year + Semester
  // 3) Code + Name
  return `${c.program} | Year ${c.year_level} Sem ${c.semester} | ${makeCourseLabel(c.course_type, c.subject_code)} ${c.course_name}`;
  }

  function getCoursesForActiveDoctorModal() {
  // For Schedule Builder slot modal:
  // show ONLY courses assigned to the currently selected doctor.
  // Supports multi-doctor assignment via get_courses.php -> doctor_ids CSV.
  const all = getFilteredCoursesForUI();
  const did = Number(state.activeDoctorId || 0);
  if (!did) return all;

  return all.filter((c) => {
    // Prefer multi-doctor mapping if available
    const ids = parseDoctorIdsCsv(c?.doctor_ids);
    if (ids.length) return ids.includes(did);
    // Fallback to legacy single doctor_id
    return Number(c?.doctor_id || 0) === did;
  });
  }

  function populateModalCourses() {
  const codeSel = document.getElementById("modal_course_code");
  const nameSel = document.getElementById("modal_course_name");
  if (!codeSel || !nameSel) return;

  const courses = getCoursesForActiveDoctorModal();
  const currentId = getHiddenCourseId();

  codeSel.innerHTML = `<option value="">Select a code</option>`;
  nameSel.innerHTML = `<option value="">Select a course</option>`;

  for (const c of courses) {
    // Use remaining_hours from backend (respects split allocations)
    const remaining = Number(c?.remaining_hours ?? 0);
    const type = String(c.course_type || "").toUpperCase();
    const isZeroHour = type === "ZH" || (Number.isFinite(remaining) && remaining === 0 && c?.total_hours > 0);

    // Course Code dropdown
    const optCode = document.createElement("option");
    optCode.value = String(c.course_id);
    const codeLabel = String(c.subject_code || "").trim();
    const codeText = codeLabel
      ? `${makeCourseLabel(c.course_type, c.subject_code)} • Y${c.year_level} S${c.semester} • ${c.course_name}`
      : `(ID ${c.course_id})`;
    optCode.textContent = isZeroHour
      ? `${codeText} [Zero Hours]`
      : `${codeText} (${formatHours(remaining)}h left)`;
    codeSel.appendChild(optCode);

    // Course Name dropdown
    const optName = document.createElement("option");
    optName.value = String(c.course_id);
    optName.textContent = isZeroHour
      ? `${courseDisplayLine(c)} [Zero Hours]`
      : `${courseDisplayLine(c)} (${formatHours(remaining)}h left)`;
    nameSel.appendChild(optName);
  }

  // Keep selection in sync after repopulating
  if (currentId) {
    codeSel.value = String(currentId);
    nameSel.value = String(currentId);
  }
  }

  function parseLocalDateTime(s) {
  // Accepts "YYYY-MM-DD HH:mm:ss" or ISO; returns Date or null
  if (!s) return null;
  const iso = String(s).includes("T") ? String(s) : String(s).replace(" ", "T");
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? null : d;
  }

  function slotDateRange(day, slot) {
  // Uses week start date from state.weeks
  const week = (state.weeks || []).find((w) => String(w.week_id) === String(state.activeWeekId));
  if (!week?.start_date) return null;

  const base = new Date(String(week.start_date) + "T00:00:00");
  const offsets = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4 };
  const dayOffset = offsets[day];
  if (dayOffset === undefined) return null;

  const startTimes = { 1: "08:30", 2: "10:10", 3: "11:40", 4: "13:10", 5: "14:50" };
  const endTimes = { 1: "10:00", 2: "11:30", 3: "13:00", 4: "14:40", 5: "16:20" };

  const start = new Date(base);
  start.setDate(start.getDate() + dayOffset);
  const [sh, sm] = startTimes[slot].split(":").map(Number);
  start.setHours(sh, sm, 0, 0);

  const end = new Date(base);
  end.setDate(end.getDate() + dayOffset);
  const [eh, em] = endTimes[slot].split(":").map(Number);
  end.setHours(eh, em, 0, 0);

  return { start, end };
  }

  function isSlotUnavailable(day, slot) {
  const r = slotDateRange(day, slot);
  if (!r) return null;
  for (const u of state.unavailability || []) {
    const us = parseLocalDateTime(u.start_datetime);
    const ue = parseLocalDateTime(u.end_datetime);
    if (!us || !ue) continue;
    // overlap
    if (us < r.end && ue > r.start) return u; // Return the unavailability object
  }
  return null;
  }

  function hasAvailability(day, slot) {
  return Boolean(state.availabilityMap?.[day]?.[String(slot)]?.length);
  }

  function availabilityListForSlot(day, slot) {
  return state.availabilityMap?.[day]?.[String(slot)] || [];
  }

  function normalizeAvailabilityDay(day) {
  const d = String(day || "").trim().toUpperCase();
  const map = { SUN: "Sun", MON: "Mon", TUE: "Tue", WED: "Wed", THU: "Thu" };
  return map[d] || "";
  }

  async function refreshAvailability() {
  if (!state.activeDoctorId || !state.activeWeekId) return;
  try {
    const qs = new URLSearchParams({
      doctor_id: String(state.activeDoctorId),
      week_id: String(state.activeWeekId),
    });
    const payload = await fetchJson(`php/get_doctor_availability.php?${qs.toString()}`);
    if (!payload.success) throw new Error(payload.error || "Failed to load availability");

    const items = payload.data?.items || [];
    const map = {};
    for (const item of items) {
      const dayVal = normalizeAvailabilityDay(item.day_of_week);
      const slotVal = String(item.slot_number || "").trim();
      if (!dayVal || !slotVal) continue;
      if (!map[dayVal]) map[dayVal] = {};
      if (!map[dayVal][slotVal]) map[dayVal][slotVal] = [];
      map[dayVal][slotVal].push(item);
    }

    state.availabilityMap = map;
  } catch {
    state.availabilityMap = {};
  }
  }

  function removeBuilderPopup() {
  const existing = document.querySelector(".availability-popup.builder-popup");
  if (existing) existing.remove();
  }

  function renderAvailabilityPopup(anchor, day, slot) {
  const items = availabilityListForSlot(day, slot);
  if (!items.length || !anchor) return;

  removeBuilderPopup();

  const popup = document.createElement("div");
  popup.className = "availability-popup builder-popup";
  const names = items.map((i) => i.full_name).filter(Boolean);
  const list = names.length ? names.join(" • ") : "Doctor available";
  popup.innerHTML = `<div class="availability-popup-title">Doctor Available</div><div class="availability-popup-body">${escapeHtml(list)}</div>`;

  document.body.appendChild(popup);

  const rect = anchor.getBoundingClientRect();
  popup.style.left = `${rect.left + window.scrollX}px`;
  popup.style.top = `${rect.bottom + window.scrollY + 8}px`;

  window.setTimeout(() => popup.classList.add("open"), 10);
  }

  function renderUnavailabilityList() {
  const wrap = document.getElementById("unavailList");
  if (!wrap) return;

  const items = state.unavailability || [];
  if (!items.length) {
    wrap.innerHTML = `<div class="muted">No unavailability added for this week.</div>`;
    return;
  }

  wrap.innerHTML = "";
  for (const u of items) {
    const card = document.createElement("div");
    card.className = "course-item";
    const start = escapeHtml(u.start_datetime);
    const end = escapeHtml(u.end_datetime);
    const reason = escapeHtml(u.reason || "");
    card.innerHTML = `
      <div class="course-top">
        <div><strong>Unavailable</strong></div>
        <button class="btn btn-secondary btn-small" type="button" data-unavail-del="1" data-id="${escapeHtml(u.unavailability_id)}">Remove</button>
      </div>
      <div class="muted" style="font-size:0.9rem;">${start} ? ${end}${reason ? " • " + reason : ""}</div>
    `;
    wrap.appendChild(card);
  }
  }

  async function refreshUnavailability() {
  if (!state.activeDoctorId || !state.activeWeekId) return;
  try {
    const qs = new URLSearchParams({ doctor_id: String(state.activeDoctorId), week_id: String(state.activeWeekId) });
    const payload = await fetchJson(`php/get_unavailability.php?${qs.toString()}`);
    if (!payload.success) throw new Error(payload.error || "Failed");
    state.unavailability = payload.data?.items || [];
    renderUnavailabilityList();
  } catch (err) {
    setStatusById("unavailStatus", err.message, "error");
  }
  }

  async function setActiveDoctor(doctorId) {
  state.activeDoctorId = doctorId;
  renderDoctorsSelect();

  // REMOVED: Auto-filter was changing year/sem when switching doctors
  // Users expect filters to stay the same when switching between doctors
  // try {
  // maybeAutoSetBuilderFiltersForDoctor(doctorId);
  // } catch {
  // // ignore
  // }

  setStatusById("scheduleStatus", "Loading•");
  await loadSchedule(doctorId);
  await loadCourses();
  renderCoursesSidebar();
  await loadHoursRemainingPanel();
  await refreshUnavailability();
  await refreshAvailability();
  renderScheduleMetaHint();
  renderScheduleGrid();
  updateDoctorExportShareLinks();
  populateModalCourses();
  setStatusById("scheduleStatus", "");
  }

  function renderScheduleMetaHint() {
  const el = document.getElementById("scheduleMetaHint");
  if (!el) return;

  const wkLabel = getWeekLabel(state.activeWeekId) || (state.activeWeekId ? `Week ${state.activeWeekId}` : "");
  const f = getGlobalFilters();
  const y = f?.year_level ? `Year ${f.year_level}` : "All Years";
  const s = f?.semester ? `Sem ${f.semester}` : "All Sem";

  const parts = [];
  if (wkLabel) parts.push(wkLabel);
  parts.push("Week starts Sunday");
  parts.push("Each slot = 1 hour 30 minutes");
  parts.push(`Scope: ${y} • ${s}`);

  el.textContent = parts.join(" • ");
  }

  function renderScheduleGrid() {
    const body = document.getElementById("scheduleBody");
    if (!body) return;

    body.innerHTML = "";

    for (const slot of SLOTS) {
      const tr = document.createElement("tr");

      // Time column (always visible, never scrolls)
      const th = document.createElement("th");
      th.className = "time-cell";
      th.innerHTML = `<div class="slot-hdr"><div class="slot-hdr-num">Slot ${slot}</div><div class="slot-hdr-time">${escapeHtml(SLOT_TIMES[slot] || "")}</div></div>`;
      tr.appendChild(th);

      // Day columns
      for (const day of DAYS) {
        const td = document.createElement("td");
        const cell = document.createElement("div");
        cell.className = "slot";

        // Cancelled day: block all slots
        if (state.cancellations?.[day] !== undefined) {
          const reason = state.cancellations[day];
          cell.classList.add("filled");
          cell.style.background = "#99999922";
          cell.style.borderColor = "#99999988";
          cell.innerHTML = `
            <div class="slot-title">Canceled</div>
            <div class="slot-sub">${reason ? reason : "Doctor not coming"}</div>
          `;
          cell.style.cursor = "not-allowed";
          td.appendChild(cell);
          tr.appendChild(td);
          continue;
        }

        // Cancelled slot: show as cancelled BUT allow opening the modal to UN-cancel.
        if (state.slotCancellations?.[day]?.[String(slot)] !== undefined) {
          const reason = state.slotCancellations[day][String(slot)];
          cell.classList.add("filled");
          cell.style.background = "#99999922";
          cell.style.borderColor = "#99999988";
          cell.innerHTML = `
            <div class="slot-title">Canceled</div>
            <div class="slot-sub">${reason ? reason : "Slot canceled"}</div>
            <div class="slot-sub slot-sub-muted">Click to undo</div>
          `;
          cell.style.cursor = "pointer";
          cell.addEventListener("click", () => openSlotModal(day, slot, null));
          td.appendChild(cell);
          tr.appendChild(td);
          continue;
        }

        // Unavailable slot: block and render with reason
        const unavailInfo = isSlotUnavailable(day, slot);
        if (unavailInfo) {
          cell.classList.add("filled");
          cell.classList.add("type-unavail");
          const reason = unavailInfo.reason ? escapeHtml(unavailInfo.reason) : "Blocked";
          cell.innerHTML = `
            <div class="slot-title">Unavailable</div>
            <div class="slot-sub">${reason}</div>
          `;
          cell.style.cursor = "not-allowed";
          td.appendChild(cell);
          tr.appendChild(td);
          continue;
        }

        const hasAvail = hasAvailability(day, slot);
        if (hasAvail) {
          cell.classList.add("available-slot");
          cell.addEventListener("mouseenter", () => renderAvailabilityPopup(cell, day, slot));
          cell.addEventListener("mouseleave", () => removeBuilderPopup());
        }

        const assigned = state.scheduleGrid?.[day]?.[String(slot)];
        const assignedMatchesFilters = assigned ? doesItemMatchGlobalFilters(assigned) : true;

        if (assigned) {
          cell.classList.add("filled");

          // If the assigned course is for a different Year/Sem, show it as occupied/locked.
          if (!assignedMatchesFilters) {
            cell.style.background = "#99999922";
            cell.style.borderColor = "#99999988";
            const label = makeCourseLabel(assigned.course_type, assigned.subject_code);
            cell.innerHTML = `
              <div class="slot-title">Occupied</div>
              <div class="slot-sub">${escapeHtml(label)} • ${escapeHtml(assigned.course_name || "")}</div>
              <div class="slot-sub slot-sub-muted">Year ${escapeHtml(assigned.year_level)} • Sem ${escapeHtml(assigned.semester)}</div>
            `;
            cell.style.cursor = "not-allowed";
            td.appendChild(cell);
            tr.appendChild(td);
            continue;
          }

          // Color is per doctor (background/border set below); do not style by course type.
          if (assigned.doctor_color) {
            cell.style.background = assigned.doctor_color + "22";
            cell.style.borderColor = assigned.doctor_color + "88";
          }
          const room = assigned.room_code ? `Room ${escapeHtml(assigned.room_code)}` : "";
          cell.innerHTML = `
            <div class="slot-title">${escapeHtml(assigned.course_name)}</div>
            <div class="slot-sub">${escapeHtml(makeCourseLabel(assigned.course_type, assigned.subject_code))}${room ? " • " + room : ""}</div>
          `;
        } else {
          cell.innerHTML = `
            <div class="slot-title">Empty</div>
            <div class="slot-sub">Click to assign</div>
          `;
        }

        cell.addEventListener("click", () => openSlotModal(day, slot, assigned));
        td.appendChild(cell);
        tr.appendChild(td);

        // reset styles when reused
        if (!assigned) {
          cell.style.background = "";
          cell.style.borderColor = "";
        }
      }

      body.appendChild(tr);
    }
  }

  function renderStudentMiniGrid(grid = {}) {
    const body = document.getElementById("studentScheduleBody");
    if (!body) return;

    body.innerHTML = "";
    for (const slot of SLOTS) {
      const tr = document.createElement("tr");
      const th = document.createElement("th");
      th.innerHTML = `<div class="slot-hdr"><div class="slot-hdr-num">Slot ${slot}</div><div class="slot-hdr-time">${escapeHtml(SLOT_TIMES[slot] || "")}</div></div>`;
      tr.appendChild(th);

      for (const day of STUDENT_SCHEDULE_DAYS) {
        const td = document.createElement("td");
        const cell = document.createElement("div");
        cell.className = "slot";

        const assigned = grid?.[day]?.[String(slot)];
        if (assigned) {
          cell.classList.add("filled");
          if (assigned.doctor_color) {
            cell.style.background = assigned.doctor_color + "22";
            cell.style.borderColor = assigned.doctor_color + "88";
          }
          const label = makeCourseLabel(assigned.course_type, assigned.subject_code);
          cell.innerHTML = `
            <div class="slot-title">${escapeHtml(assigned.course_name || "")}</div>
            <div class="slot-sub">${escapeHtml(label)} • ${escapeHtml(assigned.doctor_name || "")}</div>
          `;
        } else {
          cell.innerHTML = `
            <div class="slot-title">Empty</div>
          `;
        }

        td.appendChild(cell);
        tr.appendChild(td);
      }

      body.appendChild(tr);
    }
  }

  function updateStudentScheduleMeta(program, year, semester) {
    const meta = document.getElementById("studentScheduleMeta");
    if (!meta) return;
    if (!program || !year || !semester) {
      meta.textContent = "Select program/year/semester";
      return;
    }
    meta.textContent = `${program} • Year ${year} • Sem ${semester}`;
  }

  function renderStudentProgramOptions(coursesOverride = null) {
    const select = document.getElementById("studentProgramSelect");
    if (!select) return;
    const source = coursesOverride || state.courses || [];
    const programs = Array.from(
      new Set(source.map((c) => String(c.program || "").trim()).filter(Boolean))
    ).sort();

    const current = select.value;
    select.innerHTML = '<option value="">Select program</option>';
    if (!programs.length) {
      const opt = document.createElement("option");
      opt.value = "";
      opt.textContent = "No programs found";
      opt.disabled = true;
      select.appendChild(opt);
      return;
    }
    programs.forEach((p) => {
      const opt = document.createElement("option");
      opt.value = p;
      opt.textContent = p;
      select.appendChild(opt);
    });
    if (current) select.value = current;
  }

  async function refreshStudentProgramOptions() {
    try {
      if (!state.courses?.length) {
        await loadCourses();
      }
      renderStudentProgramOptions();
    } catch {
      renderStudentProgramOptions([]);
    }
  }

  function getStudentScheduleFilters() {
    const program = document.getElementById("studentProgramSelect")?.value || "";
    const year = Number(document.getElementById("studentYearSelect")?.value || 0);
    const semester = Number(document.getElementById("studentSemesterSelect")?.value || 0);
    return { program, year, semester };
  }

  async function refreshStudentScheduleMini() {
    const { program, year, semester } = getStudentScheduleFilters();
    const status = document.getElementById("studentScheduleStatus");

    updateStudentScheduleMeta(program, year, semester);

    if (!program || !year || !semester) {
      renderStudentMiniGrid({});
      if (status) status.textContent = "Select program/year/semester to load.";
      return;
    }

    if (status) {
      status.textContent = "Loading•";
      status.className = "status";
    }

    try {
      const qs = new URLSearchParams({
        program,
        year_level: String(year),
        semester: String(semester),
      });
      if (state.activeWeekId) qs.set("week_id", String(state.activeWeekId));

      const payload = await fetchJson(`php/get_student_schedule.php?${qs.toString()}`);
      if (!payload?.success) throw new Error(payload?.error || "Failed to load student schedule.");
      renderStudentMiniGrid(payload?.data?.grid || {});
      if (status) status.textContent = "";
    } catch (err) {
      renderStudentMiniGrid({});
      if (status) {
        status.textContent = err.message || "Failed to load student schedule.";
        status.className = "status error";
      }
    }
  }

  function setStudentMiniOpen(isOpen) {
    const panel = document.getElementById("studentScheduleMini");
    if (!panel) return;
    panel.classList.toggle("open", isOpen);
    panel.setAttribute("aria-hidden", isOpen ? "false" : "true");
  }

  // Tracks whether the user has manually changed the student schedule filters,
  // in which case auto-sync from global builder filters is suppressed.
  let studentScheduleUserOverride = false;

  // Sync the student schedule panel's year/semester/program selectors to match
  // the current global builder filters (year_level, semester).
  // Auto-picks the first available program for the given year/sem if not already set.
  // Only runs when the panel is open and the user has not manually overridden.
  function autoSyncStudentScheduleFilters() {
    const panel = document.getElementById("studentScheduleMini");
    if (!panel?.classList.contains("open")) return;
    if (studentScheduleUserOverride) return;

    const f = getGlobalFilters ? getGlobalFilters() : {};
    const year = Number(f?.year_level || 0);
    const semester = Number(f?.semester || 0);
    if (!year || !semester) return;

    const yearSel = document.getElementById("studentYearSelect");
    const semSel = document.getElementById("studentSemesterSelect");
    const progSel = document.getElementById("studentProgramSelect");

    let changed = false;

    if (yearSel && String(yearSel.value) !== String(year)) {
      yearSel.value = String(year);
      changed = true;
    }
    if (semSel && String(semSel.value) !== String(semester)) {
      semSel.value = String(semester);
      changed = true;
    }

    // Auto-select program: pick first program that has courses for this year/sem,
    // or just the first program available if no match, but only if nothing is selected.
    if (progSel && !progSel.value && state.courses?.length) {
      const matchingPrograms = Array.from(
        new Set(
          state.courses
            .filter((c) => Number(c.year_level) === year && Number(c.semester) === semester)
            .map((c) => String(c.program || "").trim())
            .filter(Boolean)
        )
      ).sort();
      const allPrograms = Array.from(
        new Set(state.courses.map((c) => String(c.program || "").trim()).filter(Boolean))
      ).sort();
      const preferred = matchingPrograms[0] || allPrograms[0] || "";
      if (preferred && progSel.querySelector(`option[value="${CSS.escape(preferred)}"]`)) {
        progSel.value = preferred;
        changed = true;
      }
    }

    if (changed) {
      refreshStudentScheduleMini();
    }
  }

  function initStudentScheduleMini() {
    const panel = document.getElementById("studentScheduleMini");
    if (!panel) return;

    renderStudentProgramOptions();
    renderStudentMiniGrid({});

    const toggleBtn = document.getElementById("toggleStudentSchedule");
    toggleBtn?.addEventListener("click", async () => {
      const isOpen = panel.classList.contains("open");
      setStudentMiniOpen(!isOpen);
      if (!isOpen) {
        // Reset override so the panel auto-syncs to builder filters on open
        studentScheduleUserOverride = false;
        await refreshStudentProgramOptions();
        // Auto-sync to current global filters before loading
        autoSyncStudentScheduleFilters();
        if (!getStudentScheduleFilters().year) {
          refreshStudentScheduleMini();
        }
      }
    });

    document.getElementById("closeStudentSchedule")?.addEventListener("click", () => {
      setStudentMiniOpen(false);
    });

    document.getElementById("refreshStudentSchedule")?.addEventListener("click", () => {
      refreshStudentScheduleMini();
    });

    ["studentProgramSelect", "studentYearSelect", "studentSemesterSelect"].forEach((id) => {
      document.getElementById(id)?.addEventListener("change", () => {
        // Mark as user override so auto-sync won't clobber the user's choice
        studentScheduleUserOverride = true;
        refreshStudentScheduleMini();
      });
    });

    const header = panel.querySelector(".floating-schedule-header");
    let dragState = null;

    const stored = localStorage.getItem("dmportal_student_schedule_pos");
    if (stored) {
      try {
        const pos = JSON.parse(stored);
        if (typeof pos?.left === "number" && typeof pos?.top === "number") {
          panel.style.left = `${pos.left}px`;
          panel.style.top = `${pos.top}px`;
          panel.style.right = "auto";
          panel.style.bottom = "auto";
        }
      } catch {
        // ignore
      }
    }

    header?.addEventListener("mousedown", (e) => {
      if (e.button !== 0) return;
      const rect = panel.getBoundingClientRect();
      dragState = {
        offsetX: e.clientX - rect.left,
        offsetY: e.clientY - rect.top,
      };
      panel.classList.add("dragging");
      e.preventDefault();
    });

    window.addEventListener("mousemove", (e) => {
      if (!dragState) return;
      const left = Math.max(8, e.clientX - dragState.offsetX);
      const top = Math.max(8, e.clientY - dragState.offsetY);
      panel.style.left = `${left}px`;
      panel.style.top = `${top}px`;
      panel.style.right = "auto";
      panel.style.bottom = "auto";
      localStorage.setItem("dmportal_student_schedule_pos", JSON.stringify({ left, top }));
    });

    window.addEventListener("mouseup", () => {
      if (!dragState) return;
      dragState = null;
      panel.classList.remove("dragging");
    });
  }

  function openModal() {
    const modal = document.getElementById("slotModal");
    if (!modal) return;
    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");
  }

  function closeModal() {
    const modal = document.getElementById("slotModal");
    if (!modal) return;
    modal.classList.remove("open");
    modal.setAttribute("aria-hidden", "true");
    setStatusById("modalStatus", "");
  }

  async function updateSlotConflictHint() {
  const conflictEl = document.getElementById("modalConflict");
  if (conflictEl) {
    conflictEl.textContent = "";
    conflictEl.className = "status";
  }

  const doctorId = document.getElementById("modal_doctor_id")?.value;
  const day = document.getElementById("modal_day")?.value;
  const slot = document.getElementById("modal_slot")?.value;
  const courseId = getHiddenCourseId();
  const roomCode = getRoomCodeFromModal();

  if (!doctorId || !day || !slot || !courseId || !state.activeWeekId) return;

  // If the UI already marks it unavailable, block early
  const unavailInfo = isSlotUnavailable(String(day), Number(slot));
  if (unavailInfo) {
    const reason = unavailInfo.reason ? ` (${unavailInfo.reason})` : "";
    setStatusById("modalConflict", `Doctor is unavailable during this slot${reason}.`, "error");
    return;
  }

  // If the UI already marks it slot-cancelled, block early
  if (state.slotCancellations?.[String(day)]?.[String(slot)] !== undefined) {
    setStatusById("modalConflict", "This slot is cancelled for the doctor.", "error");
    return;
  }

  try {
    const qs = new URLSearchParams({
      doctor_id: String(doctorId),
      week_id: String(state.activeWeekId),
      day_of_week: String(day),
      slot_number: String(slot),
      course_id: String(courseId),
    });

    const roomCode = getRoomCodeFromModal();
    if (roomCode) qs.set("room_code", String(roomCode));

    const payload = await fetchJson(`php/check_slot_conflict.php?${qs.toString()}`);
    if (!payload.success) return;

    const data = payload.data || {};

    if (data.cancelled) {
      setStatusById("modalConflict", "This day is cancelled for the doctor. You cannot schedule here.", "error");
      return;
    }

    if (data.slot_cancelled) {
      setStatusById("modalConflict", "This slot is cancelled for the doctor. You cannot schedule here.", "error");
      return;
    }

    if (data.conflict) {
      const withInfo = data.conflict_with;
      setStatusById(
        "modalConflict",
        `Conflict: ${withInfo.course_name} is already scheduled in this slot with ${withInfo.doctor_name} (same Program/Year/Sem).`,
        "error"
      );
      return;
    }

    if (data.room_conflict) {
      const withInfo = data.room_conflict_with;
      setStatusById(
        "modalConflict",
        `Room conflict: Room ${withInfo.room_code} is already used in this slot by ${withInfo.doctor_name}.`,
        "error"
      );
      return;
    }

    setStatusById("modalConflict", "No conflicts detected.", "success");
  } catch (err) {
    // silent
  }
  }

  async function saveSlotFromModal() {
    const doctorId = document.getElementById("modal_doctor_id")?.value;
    const day = document.getElementById("modal_day")?.value;
    const slot = document.getElementById("modal_slot")?.value;
    const courseId = getHiddenCourseId();

    if (!doctorId || !day || !slot) {
      setStatusById("modalStatus", "Missing slot selection.", "error");
      return;
    }

    if (!courseId) {
      setStatusById("modalStatus", "Please select a course.", "error");
      return;
    }

    setStatusById("modalStatus", "Saving•");

    const fd = new FormData();
    fd.append("doctor_id", doctorId);
    if (state.activeWeekId) fd.append("week_id", String(state.activeWeekId));
    fd.append("day_of_week", day);
    fd.append("slot_number", slot);
    fd.append("course_id", courseId);
    const roomCode = getRoomCodeFromModal();
    if (roomCode && String(roomCode).length > 50) {
      setStatusById("modalStatus", "Room is too long (max 50 characters).", "error");
      return;
    }

    fd.append("room_code", normalizeSeparator(roomCode || ""));

    const cth = document.getElementById("modal_counts_towards_hours")?.checked ? "1" : "0";
    fd.append("counts_towards_hours", cth);

    const extraSel = document.getElementById("modal_extra_minutes");
    const extraMinutes = extraSel ? String(extraSel.value || "0") : "0";
    fd.append("extra_minutes", extraMinutes);

    try {
      const payload = await fetchJson("php/manage_schedule.php", { method: "POST", body: fd });
      if (!payload.success) throw new Error(payload.error || "Failed to save slot.");

      await loadSchedule(doctorId);
      renderScheduleGrid();
      updateDoctorExportShareLinks();
      await loadCourses();
      renderCoursesSidebar();
      await loadHoursRemainingPanel();
      closeModal();
      setStatusById("scheduleStatus", "Saved.", "success");
    } catch (err) {
      setStatusById("modalStatus", err.message || "Failed to save slot.", "error");
    }
  }

  async function cancelSlotFromModal() {
    const doctorId = document.getElementById("modal_doctor_id")?.value;
    const day = document.getElementById("modal_day")?.value;
    const slot = document.getElementById("modal_slot")?.value;

    if (!doctorId || !day || !slot || !state.activeWeekId) {
      setStatusById("modalStatus", "Missing slot selection.", "error");
      return;
    }

    setStatusById("modalStatus", "Canceling slot•");
    const reason = document.getElementById("modal_slot_cancel_reason")?.value || "";

    try {
      const fd = new FormData();
      fd.append("week_id", String(state.activeWeekId));
      fd.append("doctor_id", String(doctorId));
      fd.append("day_of_week", String(day));
      fd.append("slot_number", String(slot));
      fd.append("reason", String(reason));

      const payload = await fetchJson("php/set_doctor_slot_cancellation.php", { method: "POST", body: fd });
      if (!payload.success) throw new Error(payload.error || "Failed to cancel slot");

      await loadSchedule(state.activeDoctorId);
      renderScheduleGrid();

      setStatusById("scheduleStatus", "Slot canceled.", "success");
      setStatusById("modalStatus", "Slot canceled.", "success");
      setStatusById("modalConflict", "This slot is cancelled for the doctor.", "error");
    } catch (err) {
      setStatusById("modalStatus", err.message, "error");
    }
  }

  async function uncancelSlotFromModal() {
    const doctorId = document.getElementById("modal_doctor_id")?.value;
    const day = document.getElementById("modal_day")?.value;
    const slot = document.getElementById("modal_slot")?.value;

    if (!doctorId || !day || !slot || !state.activeWeekId) {
      setStatusById("modalStatus", "Missing slot selection.", "error");
      return;
    }

    setStatusById("modalStatus", "Restoring slot•");

    try {
      const fd = new FormData();
      fd.append("week_id", String(state.activeWeekId));
      fd.append("doctor_id", String(doctorId));
      fd.append("day_of_week", String(day));
      fd.append("slot_number", String(slot));

      const payload = await fetchJson("php/clear_doctor_slot_cancellation.php", { method: "POST", body: fd });
      if (!payload.success) throw new Error(payload.error || "Failed to restore slot");

      await loadSchedule(state.activeDoctorId);
      renderScheduleGrid();

      setStatusById("scheduleStatus", "Slot restored.", "success");
      setStatusById("modalStatus", "Slot restored.", "success");
      setStatusById("modalConflict", "", "");
    } catch (err) {
      setStatusById("modalStatus", err.message, "error");
    }
  }

  async function removeSlotFromModal() {
    const doctorId = document.getElementById("modal_doctor_id")?.value;
    const day = document.getElementById("modal_day")?.value;
    const slot = document.getElementById("modal_slot")?.value;

    if (!doctorId || !day || !slot) {
      setStatusById("modalStatus", "Missing slot selection.", "error");
      return;
    }

    setStatusById("modalStatus", "Removing•");

    const fd = new FormData();
    fd.append("doctor_id", doctorId);
    if (state.activeWeekId) fd.append("week_id", String(state.activeWeekId));
    fd.append("day_of_week", day);
    fd.append("slot_number", slot);
    fd.append("action", "remove");

    try {
      const payload = await fetchJson("php/manage_schedule.php", { method: "POST", body: fd });
      if (!payload.success) throw new Error(payload.error || "Failed to remove");

      await loadCourses();
      renderCoursesSidebar();
      await loadHoursRemainingPanel();

      await loadSchedule(state.activeDoctorId);
      renderScheduleGrid();

      setStatusById("scheduleStatus", `Removed (+${SLOT_HOURS}h).`, "success");
      closeModal();
    } catch (err) {
      setStatusById("modalStatus", err.message, "error");
    }
  }

  function openSlotModal(day, slot, assigned) {
  removeBuilderPopup();
  const doctorId = state.activeDoctorId;
  if (!doctorId) return;

  document.getElementById("modal_doctor_id").value = doctorId;
  document.getElementById("modal_day").value = day;
  document.getElementById("modal_slot").value = String(slot);
  document.getElementById("modalSlotLabel").value = `${day} / Slot ${slot}`;

  // IMPORTANT: set selected course first, then populate dropdowns so the selection can be restored.
  setHiddenCourseId(assigned ? String(assigned.course_id) : "");
  populateModalCourses();
  const cid = getHiddenCourseId();
  const codeSel = document.getElementById("modal_course_code");
  const nameSel = document.getElementById("modal_course_name");
  if (codeSel) codeSel.value = cid;
  if (nameSel) nameSel.value = cid;

  const preferredRoomCode = assigned?.room_code
    ? String(assigned.room_code)
    : getConsecutiveRoomCode(day, slot) || getDefaultRoomCodeForCourse(getHiddenCourseId());

  const roomInput = document.getElementById("modal_room_code");
  if (roomInput) roomInput.value = preferredRoomCode ? String(preferredRoomCode) : "";

  // counts towards hours
  // Zero-hour courses default to NOT counting towards hours - their purpose is scheduling
  // without affecting hour tracking. If explicitly saved otherwise, respect that saved value.
  const cth = document.getElementById("modal_counts_towards_hours");
  if (cth) {
    if (assigned) {
      cth.checked = Boolean(Number(assigned.counts_towards_hours ?? 1));
    } else {
      // Default for new slots: checked (counts towards hours).
      // Backend will still enforce counts_towards_hours=0 for true zero-hour courses (ZH or total_hours=0).
      cth.checked = true;
    }
  }

  // extra minutes (0/15/30/45)
  const extraSel = document.getElementById("modal_extra_minutes");
  if (extraSel) {
    const v = assigned ? Number(assigned.extra_minutes ?? 0) : 0;
    extraSel.value = [0, 15, 30, 45].includes(v) ? String(v) : "0";
  }

  // prefill cancel reason if slot is already cancelled
  const cancelReason = document.getElementById("modal_slot_cancel_reason");
  if (cancelReason) cancelReason.value = state.slotCancellations?.[day]?.[String(slot)] || "";

  setStatusById("modalConflict", "");

  // If we recently auto-switched Year/Sem for the selected doctor, explain it here.
  try {
    const note = lastBuilderAutoFilterNote;
    if (note && Number(note.doctor_id) === Number(doctorId) && Date.now() - Number(note.at || 0) < 15_000) {
      setStatusById(
        "modalStatus",
        `Filters auto-switched to Year ${note.year_level} / Sem ${note.semester} for this doctor.`,
        "success"
      );
    } else {
      setStatusById("modalStatus", "");
    }
  } catch {
    setStatusById("modalStatus", "");
  }

  openModal();
  // Lazy pre-check conflict if a course is already selected
  updateSlotConflictHint();
  }

  async function loadDoctors() {
  const payload = await fetchJson("php/get_doctors.php");
  if (!payload.success) throw new Error(payload.error || "Failed to load doctors");
  state.doctors = payload.data || [];
  }

  async function loadCourses() {
  const qs = new URLSearchParams();
  if (state.activeDoctorId) qs.set("doctor_id", String(state.activeDoctorId));
  const url = qs.toString() ? `php/get_courses.php?${qs.toString()}` : "php/get_courses.php";
  const payload = await fetchJson(url);
  if (!payload.success) throw new Error(payload.error || "Failed to load courses");
  state.courses = payload.data || [];
  }

  async function loadSchedule(doctorId) {
  const qs = new URLSearchParams({ doctor_id: doctorId });
  if (state.activeWeekId) qs.set("week_id", String(state.activeWeekId));

  const payload = await fetchJson(`php/get_schedule.php?${qs.toString()}`);
  if (!payload.success) throw new Error(payload.error || "Failed to load schedule");
  state.scheduleGrid = payload.data?.grid || {};
  state.cancellations = payload.data?.cancellations || {};
  state.slotCancellations = payload.data?.slot_cancellations || {};
  state.unavailability = payload.data?.unavailability || [];
  }

  function updateDoctorExportShareLinks() {
  const emailBtn = document.getElementById("exportDoctorEmail");
  const waBtn = document.getElementById("exportDoctorWhatsApp");

  if (!emailBtn && !waBtn) return;

  const d = (state.doctors || []).find((x) => String(x.doctor_id) === String(state.activeDoctorId));
  const weekLabel = getWeekLabel(state.activeWeekId) || (state.activeWeekId ? `Week ${state.activeWeekId}` : "");

  if (emailBtn) {
    if (d?.email) {
      emailBtn.setAttribute("aria-disabled", "false");

      if (emailBtn.dataset.sendBound !== "1") {
        emailBtn.dataset.sendBound = "1";
        emailBtn.addEventListener("click", async (e) => {
          e.preventDefault();
          e.stopPropagation();

          if (emailBtn.getAttribute("aria-disabled") === "true") {
            return;
          }

          try {
            emailBtn.classList.add("is-loading");
            const payload = await fetchJson("php/email_doctor_schedule.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({
                doctor_id: state.activeDoctorId,
                week_id: state.activeWeekId || 0,
              }),
            });

            if (payload?.success) {
              alert("Schedule emailed successfully.");
            } else {
              alert(payload?.error || "Failed to send email.");
            }
          } catch (err) {
            alert(err?.message || "Failed to send email.");
          } finally {
            emailBtn.classList.remove("is-loading");
          }
        });
      }
    } else {
      emailBtn.setAttribute("aria-disabled", "true");
    }
  }

  if (waBtn) {
    const p = normalizePhoneForWhatsApp(d?.phone_number);
    if (p) {
      const msg = buildDoctorScheduleGreetingText(d?.full_name);
      waBtn.href = buildWhatsAppSendUrl(p, msg);
      waBtn.setAttribute("aria-disabled", "false");
    } else {
      waBtn.href = "";
      waBtn.setAttribute("aria-disabled", "true");
    }
  }
  }

  function getFilteredCoursesForUI() {
  return applyPageFiltersToCourses(state.courses || []);
  }

  function getDefaultRoomCodeForCourse(courseId) {
  if (!courseId) return "";
  const c = (state.courses || []).find((x) => String(x.course_id) === String(courseId));
  return c?.default_room_code ? String(c.default_room_code) : "";
  }

  function getConsecutiveRoomCode(day, slot) {
  const prevSlot = Number(slot) - 1;
  if (prevSlot < 1) return "";
  const prev = state.scheduleGrid?.[String(day)]?.[String(prevSlot)];
  return prev?.room_code ? String(prev.room_code) : "";
  }

  function getRoomCodeFromModal() {
  return String(document.getElementById("modal_room_code")?.value || "").trim();
  }

  function normalizeSeparator(input) {
  return String(input || "").replace(/\s*[••\u2022]+\s*/g, " • ");
  }

  async function loadWeeks() {
  const payload = await fetchJson("php/get_weeks.php");
  if (!payload.success) throw new Error(payload.error || "Failed to load weeks");
  state.weeks = payload.data || [];

  // Select active week if present
  const active = state.weeks.find((w) => w.status === "active");
  state.activeWeekId = active ? Number(active.week_id) : null;
  }

  function renderWeeksSelect() {
    const sel = document.getElementById("weekSelect");
    if (!sel) return;

    sel.innerHTML = "";
    if (!state.weeks.length) {
      const opt = document.createElement("option");
      opt.value = "";
      opt.textContent = "No weeks";
      sel.appendChild(opt);
      return;
    }

    for (const w of state.weeks) {
      const opt = document.createElement("option");
      opt.value = w.week_id;
      opt.textContent = formatWeekDisplayLabel
        ? formatWeekDisplayLabel(w)
        : (formatWeekLabelWithRange ? formatWeekLabelWithRange(w) : String(w.label || `Week ${w.week_id}`));
      sel.appendChild(opt);
    }

    if (state.activeWeekId) sel.value = String(state.activeWeekId);
  }

  // -----------------------------------------------------------------------------

  async function initDashboard() {
  try {
    setStatusById("scheduleStatus", "Loading•");

    initPageFiltersUI({ yearSelectId: "builderYearFilterMain", semesterSelectId: "builderSemesterFilterMain" });

    // When the builder's year/sem filters change, auto-sync the student schedule panel if it's open.
    window.addEventListener("dmportal:pageFiltersChanged", () => {
      autoSyncStudentScheduleFilters();
    });

    await loadDoctors();
    await loadCourses();
    await loadWeeks();

    renderWeeksSelect();
    renderDoctorsSelect();
    renderCoursesSidebar();
    await loadHoursRemainingPanel();
    initStudentScheduleMini();
    refreshStudentProgramOptions();

    window.addEventListener("dmportal:globalFiltersChanged", () => {
      // Filters affect:
      // - Courses sidebar list
      // - Slot modal course dropdown
      // - Schedule grid (slots from other Year/Sem become "Occupied")
      renderCoursesSidebar();
      renderScheduleMetaHint();
      renderScheduleGrid();
      loadHoursRemainingPanel();

      // Refresh modal course dropdown if open
      if (document.getElementById("slotModal")?.classList.contains("open")) {
        populateModalCourses();
        // Re-check conflicts for the newly filtered course selection (best-effort)
        updateSlotConflictHint();
      }
    });

    // pick first doctor
    if (state.doctors.length > 0) {
      renderScheduleMetaHint();
      await setActiveDoctor(state.doctors[0].doctor_id);
    } else {
      renderScheduleGrid();
      setStatusById("scheduleStatus", "No doctors found.", "error");
    }

    document.getElementById("doctorSelect")?.addEventListener("change", async (e) => {
      const v = e.target.value;
      if (!v) {
        state.activeDoctorId = null;
        try {
          await loadCourses();
          renderCoursesSidebar();
          await loadHoursRemainingPanel();
        } catch {
          /* ignore */
        }
        renderScheduleMetaHint();
        renderScheduleGrid();
        updateDoctorExportShareLinks();
        return;
      }
      await setActiveDoctor(v);
    });

    // Week select
    document.getElementById("weekSelect")?.addEventListener("change", async (e) => {
      const v = e.target.value;
      state.activeWeekId = v ? Number(v) : null;
      if (state.activeDoctorId) {
        await loadSchedule(state.activeDoctorId);
        await refreshUnavailability();
        await refreshAvailability();
        renderScheduleMetaHint();
        renderScheduleGrid();
        updateDoctorExportShareLinks();
      }
      if (document.getElementById("studentScheduleMini")?.classList.contains("open")) {
        refreshStudentScheduleMini();
      }
    });

    // Start/Stop week
    document.getElementById("startWeekBtn")?.addEventListener("click", async () => {
      const d = document.getElementById("weekStartDate")?.value;
      if (!d) {
        setStatusById("weekManagementStatus", "Pick a start date first.", "error");
        return;
      }
      const weekType = document.getElementById("weekTypeSelect")?.value || "ACTIVE";
      
      try {
        setStatusById("weekManagementStatus", `Creating ${weekType.toLowerCase()} week...`);
        const fd = new FormData();
        fd.append("start_date", d);
        fd.append("week_type", weekType);
        
        // Make the request
        const response = await fetch("php/start_week.php", { 
          method: "POST", 
          body: fd 
        });
        
        // Log HTTP status
        console.log("HTTP Status:", response.status, response.statusText);
        console.log("Response OK?:", response.ok);
        
        // Parse JSON response
        let payload;
        try {
          payload = await response.json();
        } catch (jsonErr) {
          console.error("JSON parse error:", jsonErr);
          const text = await response.text();
          console.error("Response text:", text);
          throw new Error("Server returned invalid response.");
        }
        
        // Log for debugging
        console.log("Start week response payload:", payload);
        
        // Check if backend explicitly said success (ignore HTTP status, trust payload)
        if (payload && payload.success === true) {
          // SUCCESS PATH
          console.log("Success! Week ID:", payload.data?.week_id);
          
          // Reload weeks list
          await loadWeeks();
          renderWeeksSelect();
          
          // Auto-select the newly created week
          const newWeekId = payload.data?.week_id;
          if (newWeekId) {
            state.activeWeekId = Number(newWeekId);
            const weekSelect = document.getElementById("weekSelect");
            if (weekSelect) weekSelect.value = String(newWeekId);
          }
          
          // Refresh schedule display if doctor selected
          if (state.activeDoctorId) {
            await loadSchedule(state.activeDoctorId);
            await refreshUnavailability();
            await refreshAvailability();
            renderScheduleMetaHint();
            renderScheduleGrid();
          }
          
          const weekLabel = payload.data?.label || "Week";
          setStatusById("weekManagementStatus", `? ${weekLabel} created (${weekType})`, "success");
          
          // Clear the date input for next use
          const dateInput = document.getElementById("weekStartDate");
          if (dateInput) dateInput.value = "";
          
        } else {
          // FAILURE PATH
          const errorMsg = payload?.error || "Failed to create week.";
          console.error("Backend returned failure. Error:", errorMsg);
          console.error("Full payload:", payload);
          throw new Error(errorMsg);
        }
        
      } catch (err) {
        console.error("Caught error in startWeekBtn handler:", err);
        console.error("Error stack:", err.stack);
        setStatusById("weekManagementStatus", "? " + (err.message || "Failed to start week."), "error");
      }
    });

    document.getElementById("updateWeekTypeBtn")?.addEventListener("click", async () => {
      if (!state.activeWeekId) {
        setStatusById("weekManagementStatus", "Pick a week first.", "error");
        return;
      }
      const value = document.getElementById("weekTypeUpdate")?.value || "";
      if (!value) {
        setStatusById("weekManagementStatus", "Choose a week type to apply.", "error");
        return;
      }
      try {
        setStatusById("weekManagementStatus", "Updating week type...");
        const fd = new FormData();
        fd.append("week_id", String(state.activeWeekId));
        fd.append("week_type", value);
        const payload = await fetchJson("php/set_week_type.php", { method: "POST", body: fd });
        
        if (!payload || typeof payload.success === 'undefined') {
          throw new Error("Invalid response from server.");
        }
        
        if (!payload.success) {
          throw new Error(payload.error || "Failed to update week.");
        }
        
        document.getElementById("weekTypeUpdate").value = "";
        await loadWeeks();
        renderWeeksSelect();
        
        if (state.activeDoctorId) {
          await loadSchedule(state.activeDoctorId);
          await refreshUnavailability();
          await refreshAvailability();
          renderScheduleMetaHint();
          renderScheduleGrid();
        }
        
        setStatusById("weekManagementStatus", "Week type updated successfully.", "success");
      } catch (err) {
        console.error("Failed to update week type:", err);
        setStatusById("weekManagementStatus", err.message || "Failed to update week.", "error");
      }
    });

    // Auto-Create Next Prep Week
    document.getElementById("autoCreatePrepWeekBtn")?.addEventListener("click", async () => {
      try {
        // Find the active week
        const activeWeek = state.weeks.find(w => w.status === 'active');
        if (!activeWeek) {
          setStatusById("weekManagementStatus", "No active week found.", "error");
          return;
        }

        // Show selection modal first
        const selection = await showPrepWeekSelectionModal();
        if (!selection) {
          setStatusById("weekManagementStatus", "");
          return;
        }

        const { mode, count, autoFill, copyAvailability } = selection; // mode: 'single' or 'multiple', count: number, autoFill: boolean, copyAvailability: boolean

        // Parse start date in LOCAL timezone (not UTC)
        const [year, month, day] = activeWeek.start_date.split('-').map(Number);
        const activeStartDate = new Date(year, month - 1, day);
        
        if (mode === 'single') {
          await createSinglePrepWeek(activeWeek, activeStartDate, autoFill, copyAvailability);
        } else {
          await createMultiplePrepWeeks(activeWeek, activeStartDate, count, autoFill, copyAvailability);
        }

      } catch (err) {
        console.error("Auto-create prep week error:", err);
        setStatusById("weekManagementStatus", err.message || "Failed to create prep week.", "error");
      }
    });

    // Delete Selected Week
    document.getElementById("deleteWeekBtn")?.addEventListener("click", async () => {
      if (!state.activeWeekId) {
        setStatusById("weekManagementStatus", "Pick a week first.", "error");
        return;
      }

      const weekLabel = getWeekLabel(state.activeWeekId);
      const confirmed = await showDeleteWeekConfirmModal(weekLabel, state.activeWeekId);

      if (!confirmed) {
        setStatusById("weekManagementStatus", "");
        return;
      }

      try {
        setStatusById("weekManagementStatus", "Deleting week...");
        const fd = new FormData();
        fd.append("week_id", String(state.activeWeekId));
        const payload = await fetchJson("php/delete_week.php", { method: "POST", body: fd });
        
        if (!payload || typeof payload.success === 'undefined') {
          throw new Error("Invalid response from server.");
        }
        
        if (!payload.success) {
          throw new Error(payload.error || "Failed to delete week.");
        }
        
        // Clear active selections
        state.activeWeekId = null;
        state.activeDoctorId = null;
        
        // Reload weeks
        await loadWeeks();
        renderWeeksSelect();
        
        // Clear schedule display
        state.scheduleGrid = {};
        state.cancellations = {};
        state.slotCancellations = {};
        state.unavailability = [];
        state.availabilityMap = {};
        renderScheduleGrid();
        
        setStatusById("weekManagementStatus", `Week deleted successfully: ${weekLabel}`, "success");
      } catch (err) {
        console.error("Failed to delete week:", err);
        setStatusById("weekManagementStatus", err.message || "Failed to delete week.", "error");
      }
    });

    async function createSinglePrepWeek(activeWeek, activeStartDate, autoFill = false, copyAvailability = false) {
      // Add 7 days to get next Sunday
      const nextStartDate = new Date(activeStartDate);
      nextStartDate.setDate(activeStartDate.getDate() + 7);
      
      // Verify it's a Sunday (day 0)
      if (nextStartDate.getDay() !== 0) {
        console.error('Date calculation error: Next week not on Sunday');
        setStatusById("weekManagementStatus", "Error: Active week doesn't start on Sunday. Cannot calculate next week.", "error");
        return;
      }
      
      // Format as YYYY-MM-DD in local timezone
      const year2 = nextStartDate.getFullYear();
      const month2 = String(nextStartDate.getMonth() + 1).padStart(2, '0');
      const day2 = String(nextStartDate.getDate()).padStart(2, '0');
      const nextStartDateStr = `${year2}-${month2}-${day2}`;
      
      const nextWeekNumber = (parseInt(activeWeek.label.match(/\d+/)?.[0] || '0') || 0) + 1;

      // Check if next week already exists
      const existingNextWeek = state.weeks.find(w => w.start_date === nextStartDateStr);
      if (existingNextWeek) {
        setStatusById("weekManagementStatus", `Week already exists starting ${nextStartDateStr}`, "error");
        return;
      }

      // Show confirmation modal
      const confirmed = await showAutoCreatePrepWeekConfirmModal(
        activeWeek.label,
        `Week ${nextWeekNumber}`,
        nextStartDateStr,
        'single'
      );

      if (!confirmed) {
        setStatusById("weekManagementStatus", "");
        return;
      }

      setStatusById("weekManagementStatus", "Creating prep week...");
      
      const fd = new FormData();
      fd.append("start_date", nextStartDateStr);
      fd.append("week_type", "PREP");
      
      const payload = await fetchJson("php/start_week.php", { method: "POST", body: fd });

      const newWeekId = payload.data?.week_id;
      const weekLabel = payload.data?.label || "Week";

      // If copy availability is enabled, clone from previous week
      if (copyAvailability && newWeekId) {
        try {
          setStatusById("weekManagementStatus", "Copying availability...");
          await copyAvailabilityFromPreviousWeek(activeWeek.week_id, newWeekId);
        } catch (err) {
          console.error("Failed to copy availability:", err);
          // Continue anyway
        }
      }

      // If auto-fill is enabled, generate and preview schedule
      if (autoFill && newWeekId) {
        try {
          setStatusById("weekManagementStatus", "Generating schedule...");
          
          const schedFd = new FormData();
          schedFd.append("week_id", newWeekId);
          const schedPayload = await fetchJson("php/auto_generate_prep_schedule.php", { method: "POST", body: schedFd });
          
          if (schedPayload.success && schedPayload.data?.schedule) {
            const schedule = schedPayload.data.schedule;
            
            if (schedule.length === 0) {
              setStatusById("weekManagementStatus", `✓ ${weekLabel} created (PREP) - No schedule generated (no doctor availability)`, "success");
            } else {
              // Show preview modal
              const accepted = await showSchedulePreviewModal(newWeekId, weekLabel, schedule);
              
              if (accepted) {
                // Apply the schedule by saving all slots
                setStatusById("weekManagementStatus", "Applying schedule...");
                await applyScheduleToWeek(newWeekId, window._previewSchedule || schedule);
                
                // Refresh to show the new schedule
                await loadWeeks();
                renderWeeksSelect();
                // Switch to the new week
                state.activeWeekId = newWeekId;
                await refreshSchedule();
                setStatusById("weekManagementStatus", `✓ ${weekLabel} created with auto-filled schedule`, "success");
              } else {
                setStatusById("weekManagementStatus", `✓ ${weekLabel} created (PREP) - Schedule not applied`, "success");
              }
            }
          } else {
            setStatusById("weekManagementStatus", `✓ ${weekLabel} created (PREP) - Failed to generate schedule`, "warning");
          }
        } catch (err) {
          console.error("Auto-fill schedule error:", err);
          setStatusById("weekManagementStatus", `✓ ${weekLabel} created (PREP) - Schedule generation failed`, "warning");
        }
      } else {
        // No auto-fill, just refresh
        await loadWeeks();
        renderWeeksSelect();
        setStatusById("weekManagementStatus", `✓ ${weekLabel} created (PREP)`, "success");
      }
    }

    async function createMultiplePrepWeeks(activeWeek, activeStartDate, count, autoFill = false, copyAvailability = false) {
      // Calculate all weeks first
      const weeksToCreate = [];
      let currentDate = new Date(activeStartDate);
      let currentWeekNumber = parseInt(activeWeek.label.match(/\d+/)?.[0] || '0') || 0;

      for (let i = 0; i < count; i++) {
        currentDate.setDate(currentDate.getDate() + 7);
        currentWeekNumber++;

        const year = currentDate.getFullYear();
        const month = String(currentDate.getMonth() + 1).padStart(2, '0');
        const day = String(currentDate.getDate()).padStart(2, '0');
        const dateStr = `${year}-${month}-${day}`;

        // Check if week already exists
        const existing = state.weeks.find(w => w.start_date === dateStr);
        if (!existing) {
          weeksToCreate.push({
            weekNumber: currentWeekNumber,
            startDate: dateStr,
            dateObj: new Date(currentDate)
          });
        }
      }

      if (weeksToCreate.length === 0) {
        setStatusById("weekManagementStatus", "All weeks in range already exist.", "error");
        return;
      }

      // Show confirmation modal with all weeks
      const confirmed = await showAutoCreatePrepWeekConfirmModal(
        activeWeek.label,
        null,
        null,
        'multiple',
        weeksToCreate
      );

      if (!confirmed) {
        setStatusById("weekManagementStatus", "");
        return;
      }

      // Create weeks one by one with progress
      let created = 0;
      let skipped = 0;
      let sourceWeekId = activeWeek.week_id; // Start with active week as source
      const createdWeekIds = [];

      for (let i = 0; i < weeksToCreate.length; i++) {
        const week = weeksToCreate[i];
        setStatusById("weekManagementStatus", `Creating Week ${week.weekNumber}... (${i + 1}/${weeksToCreate.length})`, "info");

        try {
          const fd = new FormData();
          fd.append("start_date", week.startDate);
          fd.append("week_type", "PREP");
          
          const payload = await fetchJson("php/start_week.php", { method: "POST", body: fd });
          const newWeekId = payload.data?.week_id;
          const weekLabel = payload.data?.label || `Week ${week.weekNumber}`;
          
          if (newWeekId) {
            // Copy availability if enabled
            if (copyAvailability) {
              try {
                await copyAvailabilityFromPreviousWeek(sourceWeekId, newWeekId);
                // Update source for next week (chain copying)
                sourceWeekId = newWeekId;
              } catch (err) {
                console.error(`Failed to copy availability for Week ${week.weekNumber}:`, err);
              }
            }
            createdWeekIds.push({ weekId: newWeekId, weekLabel });
            created++;
          }
        } catch (err) {
          console.error(`Failed to create Week ${week.weekNumber}:`, err);
          skipped++;
        }

        // Small delay to show progress
        await new Promise(resolve => setTimeout(resolve, 200));
      }

      // If auto-fill is enabled, generate schedules for all created weeks
      if (autoFill && createdWeekIds.length > 0) {
        try {
          setStatusById("weekManagementStatus", "Generating schedules...", "info");

          const allWeeksData = [];
          for (const weekInfo of createdWeekIds) {
            try {
              const schedFd = new FormData();
              schedFd.append("week_id", weekInfo.weekId);
              const schedPayload = await fetchJson("php/auto_generate_prep_schedule.php", { method: "POST", body: schedFd });
              
              console.log(`Schedule response for ${weekInfo.weekLabel}:`, schedPayload);
              
              if (schedPayload.success && schedPayload.data?.schedule) {
                allWeeksData.push({
                  weekId: weekInfo.weekId,
                  weekLabel: weekInfo.weekLabel,
                  schedule: schedPayload.data.schedule
                });
              }
            } catch (err) {
              console.error(`Failed to generate schedule for ${weekInfo.weekLabel}:`, err);
            }
          }

          if (allWeeksData.length > 0) {
            // Show multi-week preview modal
            const accepted = await showSchedulePreviewModal(null, null, null, allWeeksData);
            
            if (accepted) {
              // Apply all schedules
              setStatusById("weekManagementStatus", "Applying schedules...", "info");
              for (const weekData of allWeeksData) {
                try {
                  await applyScheduleToWeek(weekData.weekId, weekData.schedule);
                } catch (err) {
                  console.error(`Failed to apply schedule for ${weekData.weekLabel}:`, err);
                }
              }
              
              // Refresh to show the new schedules
              await loadWeeks();
              renderWeeksSelect();
              setStatusById("weekManagementStatus", `✓ Created ${created} prep week${created !== 1 ? 's' : ''} with auto-filled schedules`, "success");
            } else {
              setStatusById("weekManagementStatus", `✓ Created ${created} prep week${created !== 1 ? 's' : ''} - Schedules not applied`, "success");
            }
          } else {
            setStatusById("weekManagementStatus", `✓ Created ${created} prep week${created !== 1 ? 's' : ''} - No schedules generated`, "success");
          }
        } catch (err) {
          console.error("Auto-fill schedule error:", err);
          setStatusById("weekManagementStatus", `✓ Created ${created} prep week${created !== 1 ? 's' : ''} - Schedule generation failed`, "warning");
        }
      } else {
        // No auto-fill, just refresh
        await loadWeeks();
        renderWeeksSelect();
        const summary = `✓ Created ${created} prep week${created !== 1 ? 's' : ''}${skipped > 0 ? ` (${skipped} skipped)` : ''}`;
        setStatusById("weekManagementStatus", summary, "success");
      }
    }

    document.getElementById("stopWeekBtn")?.addEventListener("click", async () => {
      try {
        setStatusById("weekManagementStatus", "Stopping active week...");
        const payload = await fetchJson("php/stop_week.php", { method: "POST", body: new FormData() });
        
        if (!payload || typeof payload.success === 'undefined') {
          throw new Error("Invalid response from server.");
        }
        
        if (!payload.success) {
          throw new Error(payload.error || "Failed to stop week.");
        }
        
        await loadWeeks();
        renderWeeksSelect();
        
        if (state.activeDoctorId) {
          await loadSchedule(state.activeDoctorId);
          await refreshUnavailability();
          await refreshAvailability();
          renderScheduleMetaHint();
          renderScheduleGrid();
        }
        
        setStatusById("weekManagementStatus", "Active week stopped successfully.", "success");
      } catch (err) {
        console.error("Failed to stop week:", err);
        setStatusById("weekManagementStatus", err.message || "Failed to stop week.", "error");
      }
    });

    document.getElementById("exportDoctorXls")?.addEventListener("click", () => {
      if (!state.activeDoctorId) return;
      const qs = new URLSearchParams({ doctor_id: String(state.activeDoctorId) });
      if (state.activeWeekId) qs.set("week_id", String(state.activeWeekId));
      window.location.href = `php/export_doctor_week_xls.php?${qs.toString()}`;
    });

    document.getElementById("exportAllDoctorsXls")?.addEventListener("click", () => {
      const qs = new URLSearchParams();
      if (state.activeWeekId) qs.set("week_id", String(state.activeWeekId));
      window.location.href = `php/export_all_doctors_week_xls.php?${qs.toString()}`;
    });

    document.getElementById("exportPrepWeeksXls")?.addEventListener("click", () => {
      const qs = new URLSearchParams();
      window.location.href = `php/export_prep_weeks_xls.php?${qs.toString()}`;
    });

    // Send schedules to teachers WITH schedules
    document.getElementById("emailScheduleTeachers")?.addEventListener("click", async () => {
      if (!state.activeWeekId) {
        showEmailAllTeachersResultModal("Error", "Please select a week first.", "error");
        return;
      }

      const weekLabel = getWeekLabel(state.activeWeekId) || `Week ${state.activeWeekId}`;
      
      // Get preview of who will be sent
      try {
        const previewPayload = await fetchJson(`php/email_all_teachers_preview.php?week_id=${state.activeWeekId}`);
        if (!previewPayload?.success) {
          showEmailAllTeachersResultModal("Error", previewPayload?.error || "Failed to load preview.", "error");
          return;
        }
        
        showEmailScheduleConfirmModal(weekLabel, previewPayload.data, async () => {
          const btn = document.getElementById("emailScheduleTeachers");
          try {
            if (btn) {
              btn.classList.add("is-loading");
              btn.disabled = true;
            }

            const payload = await fetchJson("php/email_schedule_teachers.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({
                week_id: state.activeWeekId || 0,
              }),
            });

            if (payload?.success) {
              const msg = payload.message || `Sent ${payload.sent || 0} schedule email(s).`;
              showEmailAllTeachersResultModal("Success", msg, "success", payload);
            } else {
              showEmailAllTeachersResultModal("Error", payload?.error || "Failed to send emails.", "error");
            }
          } catch (err) {
            showEmailAllTeachersResultModal("Error", err?.message || "Failed to send emails.", "error");
          } finally {
            if (btn) {
              btn.classList.remove("is-loading");
              btn.disabled = false;
            }
          }
        });
      } catch (err) {
        showEmailAllTeachersResultModal("Error", err?.message || "Failed to load preview.", "error");
      }
    });

    // Send no-schedule notifications to teachers WITHOUT schedules
    document.getElementById("emailNoScheduleTeachers")?.addEventListener("click", async () => {
      if (!state.activeWeekId) {
        showEmailAllTeachersResultModal("Error", "Please select a week first.", "error");
        return;
      }

      const weekLabel = getWeekLabel(state.activeWeekId) || `Week ${state.activeWeekId}`;
      
      // Get preview of who will be notified
      try {
        const previewPayload = await fetchJson(`php/email_all_teachers_preview.php?week_id=${state.activeWeekId}`);
        if (!previewPayload?.success) {
          showEmailAllTeachersResultModal("Error", previewPayload?.error || "Failed to load preview.", "error");
          return;
        }
        
        showEmailNoScheduleConfirmModal(weekLabel, previewPayload.data, async () => {
          const btn = document.getElementById("emailNoScheduleTeachers");
          try {
            if (btn) {
              btn.classList.add("is-loading");
              btn.disabled = true;
            }

            const payload = await fetchJson("php/email_no_schedule_teachers.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({
                week_id: state.activeWeekId || 0,
              }),
            });

            if (payload?.success) {
              const msg = payload.message || `Sent ${payload.sent_no_schedule || 0} no-schedule notification(s).`;
              showEmailAllTeachersResultModal("Success", msg, "success", payload);
            } else {
              showEmailAllTeachersResultModal("Error", payload?.error || "Failed to send emails.", "error");
            }
          } catch (err) {
            showEmailAllTeachersResultModal("Error", err?.message || "Failed to send emails.", "error");
          } finally {
            if (btn) {
              btn.classList.remove("is-loading");
              btn.disabled = false;
            }
          }
        });
      } catch (err) {
        showEmailAllTeachersResultModal("Error", err?.message || "Failed to load preview.", "error");
      }
    });

    // Unavailability add/remove
    document.getElementById("addUnavailBtn")?.addEventListener("click", async () => {
      if (!state.activeDoctorId || !state.activeWeekId) {
        setStatusById("unavailStatus", "Select a week and a doctor first.", "error");
        return;
      }

      const start = document.getElementById("unavailStart")?.value;
      const end = document.getElementById("unavailEnd")?.value;
      const reason = document.getElementById("unavailReason")?.value || "";

      if (!start || !end) {
        setStatusById("unavailStatus", "Start and end are required.", "error");
        return;
      }

      try {
        setStatusById("unavailStatus", "Saving•");
        const fd = new FormData();
        fd.append("doctor_id", String(state.activeDoctorId));
        // datetime-local returns YYYY-MM-DDTHH:mm
        fd.append("start_datetime", String(start).replace("T", " ") + ":00");
        fd.append("end_datetime", String(end).replace("T", " ") + ":00");
        fd.append("reason", String(reason));
        await fetchJson("php/add_unavailability.php", { method: "POST", body: fd });
        setStatusById("unavailStatus", "Saved.", "success");
        await refreshUnavailability();
        renderScheduleMetaHint();
        renderScheduleGrid();
      } catch (err) {
        setStatusById("unavailStatus", err.message, "error");
      }
    });

    document.getElementById("unavailList")?.addEventListener("click", async (e) => {
      const btn = e.target?.closest?.("button[data-unavail-del]");
      if (!btn) return;
      const id = btn.dataset.id;
      if (!id) return;

      const ok = await window.dmportal.showDeleteConfirm({
        title: "Remove Unavailability",
        message: "Remove this unavailability block?",
        itemType: "unavailability period",
        confirmText: "Remove"
      });
      if (!ok) return;

      try {
        setStatusById("unavailStatus", "Removing•");
        const fd = new FormData();
        fd.append("unavailability_id", String(id));
        await fetchJson("php/delete_unavailability.php", { method: "POST", body: fd });
        setStatusById("unavailStatus", "Removed.", "success");
        await refreshUnavailability();
        renderScheduleMetaHint();
        renderScheduleGrid();
      } catch (err) {
        setStatusById("unavailStatus", err.message, "error");
      }
    });

    // Cancel/uncancel day
    document.getElementById("cancelDayBtn")?.addEventListener("click", async () => {
      if (!state.activeDoctorId || !state.activeWeekId) {
        setStatusById("cancelStatus", "Select a week and a doctor first.", "error");
        return;
      }
      const day = document.getElementById("cancelDaySelect")?.value;
      const reason = document.getElementById("cancelReason")?.value || "";
      const fd = new FormData();
      fd.append("week_id", String(state.activeWeekId));
      fd.append("doctor_id", String(state.activeDoctorId));
      fd.append("day_of_week", day);
      fd.append("reason", reason);
      await fetchJson("php/set_doctor_cancellation.php", { method: "POST", body: fd });
      setStatusById("cancelStatus", "Day canceled.", "success");
      await loadSchedule(state.activeDoctorId);
      renderScheduleMetaHint();
      renderScheduleGrid();
    });

    document.getElementById("uncancelDayBtn")?.addEventListener("click", async () => {
      if (!state.activeDoctorId || !state.activeWeekId) {
        setStatusById("cancelStatus", "Select a week and a doctor first.", "error");
        return;
      }
      const day = document.getElementById("cancelDaySelect")?.value;
      const fd = new FormData();
      fd.append("week_id", String(state.activeWeekId));
      fd.append("doctor_id", String(state.activeDoctorId));
      fd.append("day_of_week", day);
      await fetchJson("php/clear_doctor_cancellation.php", { method: "POST", body: fd });
      setStatusById("cancelStatus", "Day restored.", "success");
      await loadSchedule(state.activeDoctorId);
      renderScheduleMetaHint();
      renderScheduleGrid();
    });

    // Schedule refresh
    document.getElementById("refreshSchedule")?.addEventListener("click", async () => {
      if (!state.activeDoctorId) return;
      await loadSchedule(state.activeDoctorId);
      await refreshAvailability();
      renderScheduleMetaHint();
      renderScheduleGrid();
      await loadHoursRemainingPanel();
    });

    // Modal buttons
    document.getElementById("modalSave")?.addEventListener("click", saveSlotFromModal);
    document.getElementById("modalRemove")?.addEventListener("click", removeSlotFromModal);
    document.getElementById("modalCancelSlot")?.addEventListener("click", cancelSlotFromModal);
    document.getElementById("modalUncancelSlot")?.addEventListener("click", uncancelSlotFromModal);

    // Conflict hint
    async function onCoursePicked(courseId) {
      setHiddenCourseId(courseId);

      const defaultCode = getDefaultRoomCodeForCourse(courseId);
      const roomInput = document.getElementById("modal_room_code");
      if (roomInput && defaultCode) {
        roomInput.value = String(defaultCode);
      }

      updateSlotConflictHint();
    }

    document.getElementById("modal_course_code")?.addEventListener("change", async (e) => {
      const v = e.target?.value || "";
      // Sync other dropdown
      const nameSel = document.getElementById("modal_course_name");
      if (nameSel) nameSel.value = v;
      await onCoursePicked(v);
    });

    document.getElementById("modal_course_name")?.addEventListener("change", async (e) => {
      const v = e.target?.value || "";
      // Sync other dropdown
      const codeSel = document.getElementById("modal_course_code");
      if (codeSel) codeSel.value = v;
      await onCoursePicked(v);
    });

    // Close handlers (backdrop, close, cancel)
    document.querySelectorAll("#slotModal [data-close='1']")?.forEach((el) => {
      el.addEventListener("click", closeModal);
    });

    // Escape to close
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape") closeModal();
    });

    setStatusById("scheduleStatus", "");
  } catch (err) {
    setStatusById("scheduleStatus", err.message, "error");
  }
  }


  window.dmportal = window.dmportal || {};
  window.dmportal.initScheduleBuilder = initDashboard;
})();

// ==========================================
// Delete Week Confirmation Modal
// ==========================================
function showDeleteWeekConfirmModal(weekLabel, weekId) {
  return new Promise((resolve) => {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("deleteWeekConfirmModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "deleteWeekConfirmModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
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
              <h3 style="margin: 0; color: var(--danger); font-size: 1.25rem;">Delete Week</h3>
              <div style="font-size: 0.85rem; color: var(--muted); margin-top: 2px;">This action cannot be undone</div>
            </div>
          </div>
        </div>

        <div class="modal-body">
          <!-- Week Info Card -->
          <div style="padding: 16px 20px; background: rgba(var(--danger-rgb), 0.08); border: 2px solid rgba(var(--danger-rgb), 0.3); border-radius: 12px; margin-bottom: 20px;">
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" style="color: var(--danger);">
                <rect x="3" y="4" width="18" height="18" rx="2" stroke="currentColor" stroke-width="2"/>
                <path d="M3 10h18M9 4v4M15 4v4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
              </svg>
              <div style="font-size: 1.15rem; font-weight: 700; color: var(--danger);">${escapeHtml(weekLabel)}</div>
            </div>
            <div style="font-size: 0.85rem; color: var(--text); line-height: 1.5;">
              You are about to <strong>permanently delete</strong> this week and all associated data.
            </div>
          </div>

          <!-- Warning Message -->
          <div style="padding: 16px; background: var(--surface-2); border-left: 4px solid var(--danger); border-radius: 8px; margin-bottom: 20px;">
            <div style="font-weight: 700; color: var(--danger); margin-bottom: 10px; display: flex; align-items: center; gap: 8px;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none">
                <path d="M12 9v4m0 4h.01M12 3a9 9 0 100 18 9 9 0 000-18z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
              <span>The following will be permanently deleted:</span>
            </div>
            <ul style="margin: 0; padding-left: 20px; font-size: 0.9rem; line-height: 1.8; color: var(--text);">
              <li>The week record itself</li>
              <li>All doctor schedules for this week</li>
              <li>All doctor availability entries</li>
              <li>All day cancellations</li>
              <li>All slot cancellations</li>
            </ul>
          </div>

          <!-- Final Warning -->
          <div style="padding: 12px 16px; background: rgba(var(--danger-rgb), 0.06); border: 1px solid rgba(var(--danger-rgb), 0.2); border-radius: 8px; text-align: center;">
            <div style="font-size: 0.9rem; color: var(--text); font-weight: 600;">
              ⚠️ This action <strong>CANNOT</strong> be undone!
            </div>
          </div>
        </div>

        <div class="modal-actions" style="display: flex; gap: 10px; justify-content: flex-end;">
          <button id="deleteWeekCancelBtn" class="btn btn-secondary" type="button">Cancel</button>
          <button id="deleteWeekConfirmBtn" class="btn btn-danger" type="button" style="min-width: 140px;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" style="vertical-align: middle; margin-right: 6px;">
              <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            Delete Week
          </button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const confirmBtn = document.getElementById("deleteWeekConfirmBtn");
    const cancelBtn = document.getElementById("deleteWeekCancelBtn");
    const backdrop = modal.querySelector(".modal-backdrop");

    function closeModal(confirmed) {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      confirmBtn?.removeEventListener("click", handleConfirm);
      cancelBtn?.removeEventListener("click", handleCancel);
      backdrop?.removeEventListener("click", handleCancel);
      resolve(confirmed);
    }

    function handleConfirm() {
      closeModal(true);
    }

    function handleCancel() {
      closeModal(false);
    }

    confirmBtn?.addEventListener("click", handleConfirm);
    cancelBtn?.addEventListener("click", handleCancel);
    backdrop?.addEventListener("click", handleCancel);

    // ESC key handler
    function handleEscape(e) {
      if (e.key === "Escape") {
        document.removeEventListener("keydown", handleEscape);
        closeModal(false);
      }
    }
    document.addEventListener("keydown", handleEscape);
  });
}

  // ==========================================
  // Email All Teachers Modals
  // ==========================================
  
  function showEmailScheduleConfirmModal(weekLabel, previewData, onConfirm) {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("emailScheduleConfirmModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "emailScheduleConfirmModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    const willSend = previewData?.will_send || [];

    const willSendList = willSend.length > 0
      ? `<div style="display:grid; gap:8px; max-height:300px; overflow-y:auto; padding:4px;">
           ${willSend.map(name => `
             <div style="padding:10px 14px; background:rgba(34, 197, 94, 0.1); border:1px solid rgba(34, 197, 94, 0.25); border-radius:8px; font-size:0.9rem;">
               <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; color:#22c55e;">
                 <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
               </svg>
               ${escapeHtml(name)}
             </div>
           `).join('')}
         </div>`
      : `<p class="muted" style="margin:8px 0 0; font-size:0.9rem;">No teachers with schedules for this week.</p>`;

    modal.innerHTML = `
      <div class="modal-backdrop" data-email-confirm-close="1"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="emailScheduleConfirmTitle" style="max-width:600px;">
        <div class="modal-header">
          <h3 id="emailScheduleConfirmTitle">Send Schedules</h3>
        </div>
        <div class="modal-body">
          <p style="margin:0 0 20px; font-size:0.95rem;">Send schedule emails for <strong>${escapeHtml(weekLabel)}</strong> to teachers with schedules?</p>
          
          <div>
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
              <svg viewBox="0 0 24 24" width="20" height="20" style="color:#22c55e;">
                <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
              </svg>
              <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:var(--success);">Teachers with schedules (${willSend.length})</strong>
            </div>
            ${willSendList}
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-email-confirm-close="1">Cancel</button>
          <button id="emailScheduleConfirmBtn" class="btn btn-primary" type="button">Send Schedules</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = () => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
    };

    modal.querySelectorAll("[data-email-confirm-close]").forEach((el) => {
      el.addEventListener("click", closeModal, { once: true });
    });

    document.getElementById("emailScheduleConfirmBtn")?.addEventListener("click", () => {
      closeModal();
      onConfirm();
    }, { once: true });
  }

  function showEmailNoScheduleConfirmModal(weekLabel, previewData, onConfirm) {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("emailNoScheduleConfirmModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "emailNoScheduleConfirmModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    const willSkip = previewData?.will_skip || [];

    const willSkipList = willSkip.length > 0
      ? `<div style="display:grid; gap:8px; max-height:300px; overflow-y:auto; padding:4px;">
           ${willSkip.map(name => `
             <div style="padding:10px 14px; background:rgba(251, 146, 60, 0.1); border:1px solid rgba(251, 146, 60, 0.25); border-radius:8px; font-size:0.9rem;">
               <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; color:#fb923c;">
                 <path fill="currentColor" d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
               </svg>
               ${escapeHtml(name)}
             </div>
           `).join('')}
         </div>`
      : `<p class="muted" style="margin:8px 0 0; font-size:0.9rem;">All teachers have schedules.</p>`;

    modal.innerHTML = `
      <div class="modal-backdrop" data-email-confirm-close="1"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="emailNoScheduleConfirmTitle" style="max-width:600px;">
        <div class="modal-header">
          <h3 id="emailNoScheduleConfirmTitle">Send No-Schedule Notifications</h3>
        </div>
        <div class="modal-body">
          <p style="margin:0 0 20px; font-size:0.95rem;">Send no-schedule notifications for <strong>${escapeHtml(weekLabel)}</strong> to teachers without schedules?</p>
          
          <div>
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
              <svg viewBox="0 0 24 24" width="20" height="20" style="color:#fb923c;">
                <path fill="currentColor" d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
              </svg>
              <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:#fb923c;">Teachers without schedules (${willSkip.length})</strong>
            </div>
            ${willSkipList}
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-email-confirm-close="1">Cancel</button>
          <button id="emailNoScheduleConfirmBtn" class="btn btn-primary" type="button">Send Notifications</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = () => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
    };

    modal.querySelectorAll("[data-email-confirm-close]").forEach((el) => {
      el.addEventListener("click", closeModal, { once: true });
    });

    document.getElementById("emailNoScheduleConfirmBtn")?.addEventListener("click", () => {
      closeModal();
      onConfirm();
    }, { once: true });
  }

  function showEmailAllTeachersConfirmModal(weekLabel, previewData, onConfirm) {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("emailAllTeachersConfirmModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "emailAllTeachersConfirmModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    const willSend = previewData?.will_send || [];
    const willSkip = previewData?.will_skip || [];

    const willSendList = willSend.length > 0
      ? `<div style="display:grid; gap:8px; max-height:220px; overflow-y:auto; padding:4px;">
           ${willSend.map(name => `
             <div style="padding:10px 14px; background:rgba(34, 197, 94, 0.1); border:1px solid rgba(34, 197, 94, 0.25); border-radius:8px; font-size:0.9rem;">
               <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; color:#22c55e;">
                 <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
               </svg>
               ${escapeHtml(name)}
             </div>
           `).join('')}
         </div>`
      : `<p class="muted" style="margin:8px 0 0; font-size:0.9rem;">No teachers with schedules for this week.</p>`;

    const willSkipList = willSkip.length > 0
      ? `<div style="display:grid; gap:8px; max-height:220px; overflow-y:auto; padding:4px;">
           ${willSkip.map(name => `
             <div style="padding:10px 14px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:8px; font-size:0.9rem; color:var(--muted);">
               <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; opacity:0.6;">
                 <path fill="currentColor" d="M19,6.41L17.59,5L12,10.59L6.41,5L5,6.41L10.59,12L5,17.59L6.41,19L12,13.41L17.59,19L19,17.59L13.41,12L19,6.41Z"/>
               </svg>
               ${escapeHtml(name)}
             </div>
           `).join('')}
         </div>`
      : `<p class="muted" style="margin:8px 0 0; font-size:0.9rem;">All teachers have schedules.</p>`;

    modal.innerHTML = `
      <div class="modal-backdrop" data-email-confirm-close="1"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="emailAllTeachersConfirmTitle" style="max-width:720px;">
        <div class="modal-header">
          <h3 id="emailAllTeachersConfirmTitle">Send Schedule to All Teachers</h3>
        </div>
        <div class="modal-body">
          <p style="margin:0 0 20px; font-size:0.95rem;">Send schedule emails for <strong>${escapeHtml(weekLabel)}</strong>?</p>
          
          <div style="margin-bottom:20px;">
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
              <svg viewBox="0 0 24 24" width="20" height="20" style="color:#22c55e;">
                <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
              </svg>
              <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:var(--success);">Will be sent (${willSend.length})</strong>
            </div>
            ${willSendList}
          </div>
          
          <div>
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
              <svg viewBox="0 0 24 24" width="20" height="20" style="opacity:0.6;">
                <path fill="currentColor" d="M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2Zm0 4-8 5-8-5V6l8 5 8-5v2Z"/>
              </svg>
              <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:var(--muted);">Will receive no-schedule notification (${willSkip.length})</strong>
            </div>
            ${willSkipList}
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-email-confirm-close="1">Cancel</button>
          <button id="emailAllTeachersConfirmBtn" class="btn btn-primary" type="button">Send Emails</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = () => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
    };

    modal.querySelectorAll("[data-email-confirm-close]").forEach((el) => {
      el.addEventListener("click", closeModal, { once: true });
    });

    document.getElementById("emailAllTeachersConfirmBtn")?.addEventListener("click", () => {
      closeModal();
      onConfirm();
    }, { once: true });
  }

  function showEmailAllTeachersResultModal(title, message, type = "", payload = null) {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("emailAllTeachersResultModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "emailAllTeachersResultModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    const iconSvg = type === "success"
      ? `<svg viewBox="0 0 24 24" width="48" height="48" style="color:#22c55e;">
           <path fill="currentColor" d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2m-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/>
         </svg>`
      : `<svg viewBox="0 0 24 24" width="48" height="48" style="color:#ef4444;">
           <path fill="currentColor" d="M13 13h-2V7h2m0 10h-2v-2h2M12 2A10 10 0 0 0 2 12a10 10 0 0 0 10 10 10 10 0 0 0 10-10A10 10 0 0 0 12 2z"/>
         </svg>`;

    // Build detailed lists if we have payload data
    let detailsHtml = '';
    if (type === "success" && payload) {
      const sent = payload.sent || 0;
      const skipped = payload.skipped || 0;
      const sentList = payload.sent_list || [];
      const skippedList = payload.skipped_list || [];
      
      detailsHtml = `
        <div style="margin-top:20px; padding-top:20px; border-top:1px solid var(--card-border);">
          ${sent > 0 ? `
            <div style="margin-bottom:${skipped > 0 ? '20px' : '0'};">
              <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
                <svg viewBox="0 0 24 24" width="20" height="20" style="color:#22c55e;">
                  <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
                </svg>
                <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:var(--success);">Sent (${sent})</strong>
              </div>
              <div style="display:grid; gap:8px; max-height:200px; overflow-y:auto; padding:4px;">
                ${sentList.map(name => `
                  <div style="padding:10px 14px; background:rgba(34, 197, 94, 0.1); border:1px solid rgba(34, 197, 94, 0.25); border-radius:8px; font-size:0.9rem;">
                    <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; color:#22c55e;">
                      <path fill="currentColor" d="M21,7L9,19L3.5,13.5L4.91,12.09L9,16.17L19.59,5.59L21,7Z"/>
                    </svg>
                    ${escapeHtml(name)}
                  </div>
                `).join('')}
              </div>
            </div>
          ` : ''}
          
          ${skipped > 0 ? `
            <div>
              <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
                <svg viewBox="0 0 24 24" width="20" height="20" style="opacity:0.6;">
                  <path fill="currentColor" d="M19,6.41L17.59,5L12,10.59L6.41,5L5,6.41L10.59,12L5,17.59L6.41,19L12,13.41L17.59,19L19,17.59L13.41,12L19,6.41Z"/>
                </svg>
                <strong style="font-size:0.85rem; text-transform:uppercase; letter-spacing:0.03em; color:var(--muted);">Skipped (${skipped})</strong>
              </div>
              <div style="display:grid; gap:8px; max-height:200px; overflow-y:auto; padding:4px;">
                ${skippedList.map(name => `
                  <div style="padding:10px 14px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:8px; font-size:0.9rem; color:var(--muted);">
                    <svg viewBox="0 0 24 24" width="16" height="16" style="display:inline-block; margin-right:6px; vertical-align:middle; opacity:0.6;">
                      <path fill="currentColor" d="M19,6.41L17.59,5L12,10.59L6.41,5L5,6.41L10.59,12L5,17.59L6.41,19L12,13.41L17.59,19L19,17.59L13.41,12L19,6.41Z"/>
                    </svg>
                    ${escapeHtml(name)}
                  </div>
                `).join('')}
              </div>
            </div>
          ` : ''}
        </div>
      `;
    }

    modal.innerHTML = `
      <div class="modal-backdrop" data-email-result-close="1"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="emailAllTeachersResultTitle" style="max-width:720px;">
        <div class="modal-header">
          <h3 id="emailAllTeachersResultTitle">${escapeHtml(title)}</h3>
        </div>
        <div class="modal-body">
          <div style="display:flex; gap:16px; align-items:flex-start;">
            <div style="flex-shrink:0;">
              ${iconSvg}
            </div>
            <div style="flex:1; padding-top:8px;">
              <p style="margin:0; line-height:1.5; font-size:0.95rem;">${escapeHtml(message)}</p>
            </div>
          </div>
          ${detailsHtml}
        </div>
        <div class="modal-actions">
          <button class="btn btn-primary" type="button" data-email-result-close="1">OK</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = () => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
    };

    modal.querySelectorAll("[data-email-result-close]").forEach((el) => {
      el.addEventListener("click", closeModal, { once: true });
    });
  }


// Prep Week Selection Modal (Single vs Multiple)
function showPrepWeekSelectionModal() {
  return new Promise((resolve) => {
    let modal = document.getElementById("prepWeekSelectionModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "prepWeekSelectionModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    modal.innerHTML = `
      <div class="modal-backdrop" data-prep-select-close="cancel"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="prepWeekSelectionTitle" style="max-width:580px;">
        <div class="modal-header" style="background:linear-gradient(135deg, rgba(var(--accent-rgb), 0.08), rgba(var(--accent-rgb), 0.02)); border-bottom:1px solid var(--card-border); padding:24px 28px;">
          <div style="display:flex; align-items:center; gap:12px;">
            <div style="width:48px; height:48px; display:flex; align-items:center; justify-content:center; background:linear-gradient(135deg, var(--accent), rgba(var(--accent-rgb), 0.8)); border-radius:12px; box-shadow:0 4px 12px rgba(var(--accent-rgb), 0.3);">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
                <rect x="3" y="4" width="18" height="18" rx="2" stroke="white" stroke-width="2"/>
                <path d="M3 10h18M9 4v4M15 4v4" stroke="white" stroke-width="2" stroke-linecap="round"/>
                <path d="M12 14v4M10 16h4" stroke="white" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </div>
            <div>
              <h3 id="prepWeekSelectionTitle" style="margin:0 0 4px; font-size:1.3rem; font-weight:700;">Create Prep Weeks</h3>
              <p style="margin:0; font-size:0.88rem; color:var(--muted);">Choose how many weeks to create</p>
            </div>
          </div>
        </div>
        <div class="modal-body" style="padding:28px;">
          
          <!-- Single Week Option -->
          <button type="button" id="prepWeekSingleBtn" style="width:100%; padding:20px; background:var(--surface-2); border:2px solid var(--card-border); border-radius:14px; cursor:pointer; transition:all 0.2s ease; margin-bottom:16px; text-align:left; display:flex; align-items:center; gap:16px;" onmouseover="this.style.borderColor='var(--accent)'; this.style.background='rgba(var(--accent-rgb), 0.05)'" onmouseout="this.style.borderColor='var(--card-border)'; this.style.background='var(--surface-2)'">
            <div style="width:56px; height:56px; display:flex; align-items:center; justify-content:center; background:linear-gradient(135deg, rgba(var(--accent-rgb), 0.15), rgba(var(--accent-rgb), 0.08)); border-radius:12px; flex-shrink:0;">
              <svg width="28" height="28" viewBox="0 0 24 24" fill="none">
                <rect x="3" y="4" width="18" height="18" rx="2" stroke="currentColor" stroke-width="2"/>
                <path d="M3 10h18M9 4v4M15 4v4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </div>
            <div style="flex:1;">
              <div style="font-size:1.1rem; font-weight:700; margin-bottom:4px; color:var(--text);">Single Week</div>
              <div style="font-size:0.88rem; color:var(--muted); line-height:1.5;">Create just the next prep week</div>
            </div>
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" style="flex-shrink:0; color:var(--muted);">
              <path d="M9 18l6-6-6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
          </button>

          <!-- Multiple Weeks Option -->
          <div style="padding:20px; background:var(--surface-2); border:2px solid var(--card-border); border-radius:14px; margin-bottom:20px;">
            <div style="display:flex; align-items:center; gap:16px; margin-bottom:16px;">
              <div style="width:56px; height:56px; display:flex; align-items:center; justify-content:center; background:linear-gradient(135deg, rgba(var(--warning-rgb), 0.15), rgba(var(--warning-rgb), 0.08)); border-radius:12px; flex-shrink:0;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none">
                  <rect x="2" y="3" width="8" height="8" rx="1" stroke="currentColor" stroke-width="2"/>
                  <rect x="14" y="3" width="8" height="8" rx="1" stroke="currentColor" stroke-width="2"/>
                  <rect x="2" y="13" width="8" height="8" rx="1" stroke="currentColor" stroke-width="2"/>
                  <rect x="14" y="13" width="8" height="8" rx="1" stroke="currentColor" stroke-width="2"/>
                </svg>
              </div>
              <div style="flex:1;">
                <div style="font-size:1.1rem; font-weight:700; margin-bottom:4px; color:var(--text);">Multiple Weeks</div>
                <div style="font-size:0.88rem; color:var(--muted); line-height:1.5;">Create a range of prep weeks</div>
              </div>
            </div>
            
            <div style="display:flex; align-items:center; gap:12px;">
              <label style="font-size:0.9rem; font-weight:600; color:var(--text);">Create next</label>
              <input type="number" id="prepWeekCountInput" min="1" value="8" style="width:80px; padding:10px 12px; font-size:1rem; font-weight:600; text-align:center; border:2px solid var(--card-border); border-radius:8px; background:var(--surface-1);" />
              <label style="font-size:0.9rem; font-weight:600; color:var(--text);">weeks</label>
              <button type="button" id="prepWeekMultipleBtn" class="btn btn-primary" style="margin-left:auto;">
                Create Range
              </button>
            </div>
          </div>

          <!-- Auto-Fill Schedule Option -->
          <div style="padding:16px 20px; background:linear-gradient(135deg, rgba(var(--accent-rgb), 0.08), rgba(var(--accent-rgb), 0.02)); border:1px solid var(--card-border); border-radius:12px; margin-bottom:12px;">
            <label style="display:flex; align-items:center; gap:12px; cursor:pointer;">
              <input type="checkbox" id="autoFillScheduleCheckbox" style="width:20px; height:20px; cursor:pointer;" />
              <div style="flex:1;">
                <div style="font-size:0.95rem; font-weight:600; color:var(--text); margin-bottom:2px;">Auto-fill schedule based on availability</div>
                <div style="font-size:0.82rem; color:var(--muted); line-height:1.4;">Automatically generate schedule using doctor availability and course hours</div>
              </div>
            </label>
          </div>

          <!-- Copy Availability Option -->
          <div style="padding:16px 20px; background:linear-gradient(135deg, rgba(var(--accent-rgb), 0.08), rgba(var(--accent-rgb), 0.02)); border:1px solid var(--card-border); border-radius:12px;">
            <label style="display:flex; align-items:center; gap:12px; cursor:pointer;">
              <input type="checkbox" id="copyAvailabilityCheckbox" style="width:20px; height:20px; cursor:pointer;" />
              <div style="flex:1;">
                <div style="font-size:0.95rem; font-weight:600; color:var(--text); margin-bottom:2px;">Copy availability from previous week</div>
                <div style="font-size:0.82rem; color:var(--muted); line-height:1.4;">Clone doctor availability and unavailability periods to new week(s)</div>
              </div>
            </label>
          </div>

        </div>
        <div class="modal-actions" style="padding:20px 28px; background:var(--surface-1); border-top:1px solid var(--card-border);">
          <button class="btn btn-secondary" type="button" data-prep-select-close="cancel" style="width:100%;">Cancel</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = (result) => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      resolve(result);
    };

    document.getElementById("prepWeekSingleBtn")?.addEventListener("click", () => {
      const autoFill = document.getElementById("autoFillScheduleCheckbox")?.checked || false;
      const copyAvailability = document.getElementById("copyAvailabilityCheckbox")?.checked || false;
      closeModal({ mode: 'single', count: 1, autoFill, copyAvailability });
    }, { once: true });

    document.getElementById("prepWeekMultipleBtn")?.addEventListener("click", () => {
      const count = parseInt(document.getElementById("prepWeekCountInput")?.value || '1');
      if (count < 1) {
        alert('Please enter a valid number of weeks (minimum 1)');
        return;
      }
      const autoFill = document.getElementById("autoFillScheduleCheckbox")?.checked || false;
      const copyAvailability = document.getElementById("copyAvailabilityCheckbox")?.checked || false;
      closeModal({ mode: 'multiple', count, autoFill, copyAvailability });
    }, { once: true });

    modal.querySelectorAll("[data-prep-select-close]").forEach((el) => {
      el.addEventListener("click", () => closeModal(null), { once: true });
    });
  });
}

// Auto-Create Prep Week Confirmation Modal
function showAutoCreatePrepWeekConfirmModal(currentWeekLabel, nextWeekLabel, nextStartDate, mode = 'single', weeksToCreate = []) {
  return new Promise((resolve) => {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    let modal = document.getElementById("autoCreatePrepWeekConfirmModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "autoCreatePrepWeekConfirmModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    const formatDate = (dateStr) => {
      const date = new Date(dateStr + 'T00:00:00');
      const options = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
      return date.toLocaleDateString('en-US', options);
    };

    let bodyContent = '';
    
    if (mode === 'single') {
      bodyContent = `
        <!-- Main Info Card -->
        <div style="padding:20px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:14px; margin-bottom:20px;">
          <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px;">
            <div style="flex:1;">
              <div style="font-size:0.8rem; text-transform:uppercase; letter-spacing:0.05em; color:var(--muted); margin-bottom:6px; font-weight:600;">Creating</div>
              <div style="font-size:1.5rem; font-weight:700; color:var(--accent);">${escapeHtml(nextWeekLabel)}</div>
            </div>
            <div style="padding:8px 16px; background:rgba(var(--warning-rgb), 0.12); border:1px solid rgba(var(--warning-rgb), 0.3); border-radius:20px; font-size:0.85rem; font-weight:700; color:var(--warning);">
              PREP
            </div>
          </div>
          
          <div style="height:1px; background:var(--card-border); margin:16px 0;"></div>
          
          <div style="display:grid; gap:12px;">
            <div style="display:flex; align-items:center; gap:10px;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="color:var(--accent); flex-shrink:0;">
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="2"/>
                <path d="M12 6v6l4 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
              </svg>
              <div>
                <div style="font-size:0.78rem; color:var(--muted); margin-bottom:2px;">Start Date</div>
                <div style="font-size:0.95rem; font-weight:600;">${formatDate(nextStartDate)}</div>
              </div>
            </div>
            
            <div style="display:flex; align-items:center; gap:10px;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="color:var(--muted); flex-shrink:0;">
                <path d="M9 11l3 3L22 4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
              <div>
                <div style="font-size:0.78rem; color:var(--muted); margin-bottom:2px;">Following</div>
                <div style="font-size:0.95rem; font-weight:600;">${escapeHtml(currentWeekLabel)}</div>
              </div>
            </div>
          </div>
        </div>

        <!-- Features List -->
        <div style="display:grid; gap:10px;">
          <div style="display:flex; align-items:flex-start; gap:10px; padding:12px 14px; background:rgba(var(--success-rgb), 0.06); border-left:3px solid var(--success); border-radius:8px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="color:var(--success); flex-shrink:0; margin-top:1px;">
              <path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <div style="font-size:0.88rem; line-height:1.5;">Created as <strong>PREP</strong> (inactive week)</div>
          </div>
          
          <div style="display:flex; align-items:flex-start; gap:10px; padding:12px 14px; background:rgba(var(--success-rgb), 0.06); border-left:3px solid var(--success); border-radius:8px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="color:var(--success); flex-shrink:0; margin-top:1px;">
              <path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <div style="font-size:0.88rem; line-height:1.5;">Schedule starts <strong>empty</strong> (no slots filled)</div>
          </div>
          
          <div style="display:flex; align-items:flex-start; gap:10px; padding:12px 14px; background:rgba(var(--success-rgb), 0.06); border-left:3px solid var(--success); border-radius:8px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" style="color:var(--success); flex-shrink:0; margin-top:1px;">
              <path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <div style="font-size:0.88rem; line-height:1.5;">Ready for manual slot assignment</div>
          </div>
        </div>
      `;
    } else {
      // Multiple weeks mode
      const weeksList = weeksToCreate.map(week => `
        <div style="display:flex; align-items:center; justify-content:space-between; padding:12px 16px; background:var(--surface-1); border:1px solid var(--card-border); border-radius:8px;">
          <div style="display:flex; align-items:center; gap:12px;">
            <div style="width:40px; height:40px; display:flex; align-items:center; justify-content:center; background:rgba(var(--accent-rgb), 0.1); border-radius:8px; font-weight:700; color:var(--accent); font-size:0.9rem;">
              ${week.weekNumber}
            </div>
            <div>
              <div style="font-weight:600; font-size:0.95rem;">Week ${week.weekNumber}</div>
              <div style="font-size:0.8rem; color:var(--muted);">${formatDate(week.startDate)}</div>
            </div>
          </div>
          <div style="padding:4px 12px; background:rgba(var(--warning-rgb), 0.1); border:1px solid rgba(var(--warning-rgb), 0.25); border-radius:12px; font-size:0.75rem; font-weight:700; color:var(--warning);">
            PREP
          </div>
        </div>
      `).join('');

      bodyContent = `
        <div style="padding:20px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:14px; margin-bottom:20px;">
          <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px;">
            <div>
              <div style="font-size:0.8rem; text-transform:uppercase; letter-spacing:0.05em; color:var(--muted); margin-bottom:6px; font-weight:600;">Creating Multiple Weeks</div>
              <div style="font-size:1.5rem; font-weight:700; color:var(--accent);">${weeksToCreate.length} Prep Week${weeksToCreate.length !== 1 ? 's' : ''}</div>
            </div>
          </div>
          
          <div style="font-size:0.88rem; color:var(--muted); line-height:1.5;">
            Following <strong>${escapeHtml(currentWeekLabel)}</strong>, all weeks will be created as PREP (inactive) with empty schedules.
          </div>
        </div>

        <div style="max-height:400px; overflow-y:auto; display:grid; gap:10px; padding:4px;">
          ${weeksList}
        </div>
      `;
    }

    modal.innerHTML = `
      <div class="modal-backdrop" data-prep-confirm-close="cancel"></div>
      <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="autoCreatePrepWeekTitle" style="max-width:580px;">
        <div class="modal-header" style="background:linear-gradient(135deg, rgba(var(--accent-rgb), 0.08), rgba(var(--accent-rgb), 0.02)); border-bottom:1px solid var(--card-border); padding:24px 28px;">
          <div style="display:flex; align-items:center; gap:12px;">
            <div style="width:48px; height:48px; display:flex; align-items:center; justify-content:center; background:linear-gradient(135deg, var(--accent), rgba(var(--accent-rgb), 0.8)); border-radius:12px; box-shadow:0 4px 12px rgba(var(--accent-rgb), 0.3);">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
                <rect x="3" y="4" width="18" height="18" rx="2" stroke="white" stroke-width="2"/>
                <path d="M3 10h18M9 4v4M15 4v4" stroke="white" stroke-width="2" stroke-linecap="round"/>
                <path d="M12 14v4M10 16h4" stroke="white" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </div>
            <div>
              <h3 id="autoCreatePrepWeekTitle" style="margin:0 0 4px; font-size:1.3rem; font-weight:700;">Confirm Prep Week${mode === 'multiple' ? 's' : ''}</h3>
              <p style="margin:0; font-size:0.88rem; color:var(--muted);">Review before creating</p>
            </div>
          </div>
        </div>
        <div class="modal-body" style="padding:28px;">
          ${bodyContent}
        </div>
        <div class="modal-actions" style="padding:20px 28px; background:var(--surface-1); border-top:1px solid var(--card-border);">
          <button class="btn btn-secondary" type="button" data-prep-confirm-close="cancel" style="flex:1;">Cancel</button>
          <button class="btn btn-primary" type="button" data-prep-confirm-close="confirm" style="flex:2;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" style="vertical-align:middle; margin-right:6px;">
              <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
            </svg>
            Create ${mode === 'multiple' ? `${weeksToCreate.length} ` : ''}Prep Week${mode === 'multiple' ? 's' : ''}
          </button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    const closeModal = (result) => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      resolve(result === 'confirm');
    };

    modal.querySelectorAll("[data-prep-confirm-close]").forEach((el) => {
      el.addEventListener("click", (e) => {
        const result = e.currentTarget.dataset.prepConfirmClose;
        closeModal(result);
      }, { once: true });
    });
  });
}


// Schedule Preview Modal with Editable Grid (Multi-Week Support)
function showSchedulePreviewModal(weekId, weekLabel, schedule, allWeeksData = null) {
  return new Promise((resolve) => {
    const escapeHtml = window.dmportal?.escapeHtml || ((s) => String(s));
    
    let modal = document.getElementById("schedulePreviewModal");
    if (!modal) {
      modal = document.createElement("div");
      modal.id = "schedulePreviewModal";
      modal.className = "modal";
      modal.setAttribute("aria-hidden", "true");
      document.body.appendChild(modal);
    }

    // If allWeeksData is provided, we're in multi-week mode
    const isMultiWeek = allWeeksData && allWeeksData.length > 0;
    let currentWeekIndex = 0;

    // Build the modal
    function buildModalContent() {
      const currentWeek = isMultiWeek ? allWeeksData[currentWeekIndex] : { weekId, weekLabel, schedule };
      const currentSchedule = currentWeek.schedule;

      // Group schedule by year
      const scheduleByYear = { 1: [], 2: [], 3: [] };
      currentSchedule.forEach(item => {
        const year = item.year || 1;
        if (!scheduleByYear[year]) scheduleByYear[year] = [];
        scheduleByYear[year].push(item);
      });

      // Build grid for each year
      const days = ['SUN', 'MON', 'TUE', 'WED', 'THU'];
      const dayLabels = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday'];
      const slots = [1, 2, 3, 4, 5];
      const slotTimes = {
        1: '8:30-10:00',
        2: '10:10-11:30',
        3: '11:40-13:00',
        4: '13:10-14:40',
        5: '14:50-16:20'
      };

      let gridsHtml = '';
      for (let year = 1; year <= 3; year++) {
        const yearSchedule = scheduleByYear[year];
        
        // Build map for quick lookup
        const slotMap = {};
        yearSchedule.forEach(item => {
          const key = `${item.day}_${item.slot}`;
          slotMap[key] = item;
        });

        gridsHtml += `
          <div style="margin-bottom: 24px;">
            <h4 style="margin: 0 0 12px; font-size: 1rem; font-weight: 700; color: var(--text);">Year ${year}</h4>
            <div style="overflow-x: auto; border: 1px solid var(--card-border); border-radius: 8px;">
              <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
                <thead>
                  <tr style="background: var(--surface-2);">
                    <th style="padding: 8px; border: 1px solid var(--card-border); font-weight: 600; text-align: center; min-width: 80px;">Slot</th>
                    ${dayLabels.map(d => `<th style="padding: 8px; border: 1px solid var(--card-border); font-weight: 600; text-align: center;">${d}</th>`).join('')}
                  </tr>
                </thead>
                <tbody>
                  ${slots.map(slot => `
                    <tr>
                      <td style="padding: 8px; border: 1px solid var(--card-border); font-weight: 600; background: var(--surface-2); text-align: center;">
                        <div>Slot ${slot}</div>
                        <div style="font-size: 0.75rem; color: var(--muted); font-weight: 400;">${slotTimes[slot]}</div>
                      </td>
                      ${days.map(day => {
                        const key = `${day}_${slot}`;
                        const item = slotMap[key];
                        if (item) {
                          return `
                            <td style="padding: 8px; border: 1px solid var(--card-border); background: rgba(var(--accent-rgb), 0.08); cursor: pointer;" 
                                data-year="${year}" data-day="${day}" data-slot="${slot}"
                                onclick="window.editScheduleSlot && window.editScheduleSlot(${year}, '${day}', ${slot})">
                              <div style="font-weight: 600; margin-bottom: 2px; color: var(--text);">${escapeHtml(item.course_code)}</div>
                              <div style="font-size: 0.75rem; color: var(--muted);">${escapeHtml(item.doctor_name)}</div>
                            </td>
                          `;
                        } else {
                          return `<td style="padding: 8px; border: 1px solid var(--card-border); background: var(--surface-1); text-align: center; color: var(--muted);">—</td>`;
                        }
                      }).join('')}
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            </div>
          </div>
        `;
      }

      // Build week list sidebar (if multi-week)
      let weekListHtml = '';
      if (isMultiWeek) {
        weekListHtml = `
          <div style="width: 220px; border-right: 1px solid var(--card-border); background: var(--surface-1); padding: 16px; overflow-y: auto;">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; font-weight: 700; color: var(--text);">Weeks to Review (${allWeeksData.length})</h4>
            <div style="display: flex; flex-direction: column; gap: 8px;">
              ${allWeeksData.map((w, idx) => `
                <button type="button" 
                        onclick="window._switchPreviewWeek && window._switchPreviewWeek(${idx})"
                        style="padding: 12px; text-align: left; background: ${idx === currentWeekIndex ? 'var(--accent)' : 'var(--surface-2)'}; 
                               color: ${idx === currentWeekIndex ? 'white' : 'var(--text)'}; 
                               border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; 
                               font-size: 0.85rem; transition: all 0.15s ease;">
                  <div style="font-weight: 600;">${escapeHtml(w.weekLabel)}</div>
                  <div style="font-size: 0.75rem; opacity: 0.8; margin-top: 2px;">${w.schedule.length} slots</div>
                </button>
              `).join('')}
            </div>
          </div>
        `;
      }

      modal.innerHTML = `
        <div class="modal-backdrop" data-schedule-preview-close="cancel"></div>
        <div class="modal-card" role="dialog" aria-modal="true" style="width: 90%; max-width: 90%; min-width: 1200px; max-height: 90vh; display: flex; flex-direction: column;">
          <div class="modal-header">
            <h3 style="margin: 0;">${isMultiWeek ? 'Review Auto-Generated Schedules' : `Preview Auto-Generated Schedule - ${escapeHtml(currentWeek.weekLabel)}`}</h3>
            <button class="btn btn-small btn-secondary" type="button" data-schedule-preview-close="cancel">Close</button>
          </div>
          <div style="display: flex; flex: 1; overflow: hidden;">
            ${weekListHtml}
            <div style="flex: 1; overflow-y: auto; padding: 20px;">
              ${!isMultiWeek ? `
                <div style="padding: 12px 16px; background: rgba(var(--accent-rgb), 0.1); border: 1px solid var(--card-border); border-radius: 8px; margin-bottom: 16px;">
                  <p style="margin: 0; font-size: 0.9rem; color: var(--text);">
                    <strong>Click on any slot to edit it.</strong> You can change the course, doctor, or remove it before applying the schedule.
                  </p>
                </div>
              ` : `
                <div style="margin-bottom: 16px;">
                  <h3 style="margin: 0 0 8px; font-size: 1.2rem; font-weight: 700; color: var(--text);">${escapeHtml(currentWeek.weekLabel)}</h3>
                  <p style="margin: 0; font-size: 0.85rem; color: var(--muted);">Click on any slot to edit. Navigate between weeks using the sidebar.</p>
                </div>
              `}
              ${gridsHtml}
            </div>
          </div>
          <div class="modal-actions">
            ${isMultiWeek ? `
              <button class="btn btn-primary" type="button" data-schedule-preview-close="accept" style="flex: 1;">Apply All Schedules</button>
            ` : `
              <button class="btn btn-primary" type="button" data-schedule-preview-close="accept" style="flex: 1;">Apply Schedule</button>
            `}
            <button class="btn btn-secondary" type="button" data-schedule-preview-close="cancel">Cancel</button>
          </div>
        </div>
      `;
    }

    buildModalContent();
    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    // Store schedule data for editing
    if (isMultiWeek) {
      window._previewAllWeeks = allWeeksData;
      window._previewSchedule = allWeeksData[currentWeekIndex].schedule;
      window._previewWeekId = allWeeksData[currentWeekIndex].weekId;
    } else {
      window._previewSchedule = schedule;
      window._previewWeekId = weekId;
      window._previewAllWeeks = null;
    }

    // Switch week function
    window._switchPreviewWeek = function(index) {
      currentWeekIndex = index;
      window._previewSchedule = allWeeksData[currentWeekIndex].schedule;
      window._previewWeekId = allWeeksData[currentWeekIndex].weekId;
      buildModalContent();
      
      // Re-attach close handlers
      modal.querySelectorAll("[data-schedule-preview-close]").forEach((el) => {
        el.addEventListener("click", (e) => {
          const action = el.getAttribute("data-schedule-preview-close");
          closeModal(action);
        }, { once: true });
      });
    };

    const closeModal = (result) => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      window._previewSchedule = null;
      window._previewWeekId = null;
      window._previewAllWeeks = null;
      window._switchPreviewWeek = null;
      resolve(result === 'accept');
    };

    modal.querySelectorAll("[data-schedule-preview-close]").forEach((el) => {
      el.addEventListener("click", (e) => {
        const action = el.getAttribute("data-schedule-preview-close");
        closeModal(action);
      }, { once: true });
    });
  });
}

// Edit individual slot in preview
window.editScheduleSlot = async function(year, day, slot) {
  const schedule = window._previewSchedule;
  if (!schedule) return;

  // Find the item
  const item = schedule.find(s => s.year === year && s.day === day && s.slot === slot);
  
  const result = await showEditSlotModal(year, day, slot, item);
  
  if (result === 'remove') {
    // Remove from schedule
    const index = schedule.findIndex(s => s.year === year && s.day === day && s.slot === slot);
    if (index !== -1) {
      schedule.splice(index, 1);
    }
    // Refresh preview modal
    document.getElementById("schedulePreviewModal")?.remove();
    await showSchedulePreviewModal(window._previewWeekId, 'Week', schedule);
  } else if (result) {
    // Update item
    if (item) {
      Object.assign(item, result);
    } else {
      schedule.push({ year, day, slot, ...result });
    }
    // Refresh preview modal
    document.getElementById("schedulePreviewModal")?.remove();
    await showSchedulePreviewModal(window._previewWeekId, 'Week', schedule);
  }
};

// Modal to edit a specific slot
function showEditSlotModal(year, day, slot, currentItem) {
  return new Promise((resolve) => {
    // Remove any existing modal to avoid conflicts
    const existingModal = document.getElementById("editScheduleSlotModal");
    if (existingModal) {
      existingModal.remove();
    }

    const modal = document.createElement("div");
    modal.id = "editScheduleSlotModal";
    modal.className = "modal";
    modal.setAttribute("aria-hidden", "true");
    document.body.appendChild(modal);

    const dayLabels = { SUN: 'Sunday', MON: 'Monday', TUE: 'Tuesday', WED: 'Wednesday', THU: 'Thursday' };
    const slotTimes = { 1: '8:30-10:00', 2: '10:10-11:30', 3: '11:40-13:00', 4: '13:10-14:40', 5: '14:50-16:20' };

    modal.innerHTML = `
      <div class="modal-backdrop"></div>
      <div class="modal-card" role="dialog" aria-modal="true" style="max-width: 500px;">
        <div class="modal-header">
          <h3>Edit Slot - Year ${year}, ${dayLabels[day]}, Slot ${slot} (${slotTimes[slot]})</h3>
          <button class="btn btn-small btn-secondary" type="button" id="editSlotCloseBtn">Close</button>
        </div>
        <div class="modal-body">
          <form id="editSlotForm">
            <div class="field">
              <label for="editSlotCourse">Course</label>
              <select id="editSlotCourse">
                <option value="">Loading courses...</option>
              </select>
            </div>
            <div class="field">
              <label for="editSlotDoctor">Doctor</label>
              <select id="editSlotDoctor">
                <option value="">Loading doctors...</option>
              </select>
            </div>
            <div class="field">
              <label for="editSlotYear">Year</label>
              <select id="editSlotYear">
                <option value="1" ${year === 1 ? 'selected' : ''}>Year 1</option>
                <option value="2" ${year === 2 ? 'selected' : ''}>Year 2</option>
                <option value="3" ${year === 3 ? 'selected' : ''}>Year 3</option>
              </select>
            </div>
          </form>
        </div>
        <div class="modal-actions">
          <button class="btn btn-primary" type="button" id="saveSlotBtn">Save</button>
          ${currentItem ? '<button class="btn btn-danger" type="button" id="removeSlotBtn">Remove</button>' : ''}
          <button class="btn btn-secondary" type="button" id="editSlotCancelBtn">Cancel</button>
        </div>
      </div>
    `;

    modal.classList.add("open");
    modal.setAttribute("aria-hidden", "false");

    // Load courses and doctors from API
    const courseSelect = document.getElementById("editSlotCourse");
    const doctorSelect = document.getElementById("editSlotDoctor");
    
    const fetchJson = window.dmportal?.fetchJson;
    
    // Fetch and populate courses
    fetchJson("php/get_courses.php", { method: "GET" })
      .then(payload => {
        // Clear loading option
        courseSelect.innerHTML = '<option value="">Select course...</option>';
        
        if (payload.success && payload.data) {
          payload.data.forEach(c => {
            const opt = document.createElement("option");
            opt.value = c.course_id;
            opt.textContent = `${c.subject_code} - ${c.course_name}`;
            if (currentItem && c.course_id === currentItem.course_id) {
              opt.selected = true;
            }
            courseSelect.appendChild(opt);
          });
        }
      })
      .catch(err => {
        console.error("Failed to load courses:", err);
        courseSelect.innerHTML = '<option value="">Error loading courses</option>';
      });
    
    // Fetch and populate doctors
    fetchJson("php/get_doctors.php", { method: "GET" })
      .then(payload => {
        // Clear loading option
        doctorSelect.innerHTML = '<option value="">Select doctor...</option>';
        
        if (payload.success && payload.data) {
          payload.data.forEach(d => {
            const opt = document.createElement("option");
            opt.value = d.doctor_id;
            opt.textContent = d.full_name;
            if (currentItem && d.doctor_id === currentItem.doctor_id) {
              opt.selected = true;
            }
            doctorSelect.appendChild(opt);
          });
        }
      })
      .catch(err => {
        console.error("Failed to load doctors:", err);
        doctorSelect.innerHTML = '<option value="">Error loading doctors</option>';
      });

    const closeModal = (result) => {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      setTimeout(() => modal.remove(), 300); // Remove after animation
      resolve(result);
    };

    // Attach event listeners to buttons
    const saveBtn = document.getElementById("saveSlotBtn");
    const removeBtn = document.getElementById("removeSlotBtn");
    const closeBtn = document.getElementById("editSlotCloseBtn");
    const cancelBtn = document.getElementById("editSlotCancelBtn");
    const backdrop = modal.querySelector(".modal-backdrop");

    if (saveBtn) {
      saveBtn.addEventListener("click", () => {
        const courseId = parseInt(courseSelect.value);
        const doctorId = parseInt(doctorSelect.value);
        const selectedYear = parseInt(document.getElementById("editSlotYear").value);

        if (!courseId || !doctorId) {
          alert("Please select both course and doctor");
          return;
        }

        // Get selected option text
        const courseText = courseSelect.options[courseSelect.selectedIndex].textContent;
        const doctorText = doctorSelect.options[doctorSelect.selectedIndex].textContent;
        
        // Extract course code from "CODE - NAME" format
        const courseCode = courseText.split(' - ')[0] || '';
        const courseName = courseText.split(' - ')[1] || courseText;

        closeModal({
          course_id: courseId,
          course_code: courseCode,
          course_name: courseName,
          doctor_id: doctorId,
          doctor_name: doctorText,
          year: selectedYear
        });
      });
    }

    if (removeBtn) {
      removeBtn.addEventListener("click", async () => {
        const ok = await window.dmportal.showDeleteConfirm({
          title: "Remove Slot",
          message: "Remove this slot from the schedule?",
          itemType: "scheduled slot",
          confirmText: "Remove"
        });
        if (ok) {
          closeModal('remove');
        }
      });
    }

    if (closeBtn) {
      closeBtn.addEventListener("click", () => closeModal(null));
    }

    if (cancelBtn) {
      cancelBtn.addEventListener("click", () => closeModal(null));
    }

    if (backdrop) {
      backdrop.addEventListener("click", () => closeModal(null));
    }
  });
}



// Apply schedule to week by saving all slots
async function applyScheduleToWeek(weekId, schedule) {
  const fetchJson = window.dmportal?.fetchJson;
  if (!fetchJson) {
    throw new Error("fetchJson is not available");
  }

  if (!schedule || schedule.length === 0) {
    return;
  }

  let successCount = 0;
  let errorCount = 0;

  for (const item of schedule) {
    try {
      // Convert day from uppercase (SUN, MON) to capitalized (Sun, Mon) for database ENUM
      const dayCapitalized = item.day.charAt(0).toUpperCase() + item.day.slice(1).toLowerCase();
      
      const fd = new FormData();
      fd.append("week_id", weekId);
      fd.append("doctor_id", item.doctor_id);
      fd.append("day_of_week", dayCapitalized);
      fd.append("slot_number", item.slot);
      fd.append("course_id", item.course_id);
      fd.append("action", "set");
      
      const payload = await fetchJson("php/manage_schedule.php", { method: "POST", body: fd });
      
      if (payload.success) {
        successCount++;
      } else {
        errorCount++;
        console.error(`Failed to save slot ${item.day} ${item.slot}:`, payload.error);
      }
    } catch (err) {
      errorCount++;
      console.error(`Error saving slot ${item.day} ${item.slot}:`, err);
    }
  }

  console.log(`Schedule applied: ${successCount} successful, ${errorCount} failed`);
  
  if (errorCount > 0) {
    throw new Error(`Some slots failed to save (${errorCount}/${schedule.length})`);
  }
}


// Copy availability from one week to another
async function copyAvailabilityFromPreviousWeek(sourceWeekId, targetWeekId) {
  const fetchJson = window.dmportal?.fetchJson;
  if (!fetchJson) {
    throw new Error("fetchJson is not available");
  }

  const fd = new FormData();
  fd.append("source_week_id", sourceWeekId);
  fd.append("target_week_id", targetWeekId);
  
  const payload = await fetchJson("php/copy_week_availability.php", { method: "POST", body: fd });
  
  if (!payload.success) {
    throw new Error(payload.error || "Failed to copy availability");
  }
  
  return payload.data;
}
