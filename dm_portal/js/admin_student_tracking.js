/**
 * Admin Panel - Student Attendance Tracking
 */

(function () {
  'use strict';

  console.log('[Student Tracking] Script loaded');

  let allTerms = [];
  let allWeeks = [];
  let allStudents = [];
  let allCourses = [];

  function init() {
    console.log('[Student Tracking] Initializing...');
    loadTerms();
    setupEventListeners();
  }

  function loadTerms() {
    console.log('[Student Tracking] Loading terms...');
    fetch('php/get_terms.php')
      .then(r => r.json())
      .then(data => {
        console.log('[Student Tracking] Terms loaded:', data);
        if (data.success && Array.isArray(data.data)) {
          allTerms = data.data;
          populateTermDropdown();
        }
      })
      .catch(err => console.error('[Student Tracking] Failed to load terms:', err));
  }

  function populateTermDropdown() {
    const sel = document.getElementById('studentTrackingTermFilter');
    if (!sel) return;

    sel.innerHTML = '<option value="">All Terms</option>';

    let activeTermId = null;
    allTerms.forEach(t => {
      const opt = document.createElement('option');
      opt.value = t.term_id;
      
      // Build label with academic year info
      let label = t.label || `Semester ${t.semester}`;
      
      if (t.academic_year_label) {
        label += ` - ${t.academic_year_label}`;
      } else if (t.academic_year_id) {
        label += ` (Year ${t.academic_year_id})`;
      }
      
      if (t.status === 'active') {
        label += ' (Active)';
        opt.selected = true;
        activeTermId = t.term_id;
      }
      
      opt.textContent = label;
      sel.appendChild(opt);
    });
    
    // Load weeks for the active term
    if (activeTermId) {
      loadWeeks(activeTermId);
    }
  }

  function loadWeeks(termId) {
    if (!termId) {
      allWeeks = [];
      populateWeekDropdowns();
      return;
    }

    fetch(`php/get_weeks.php?term_id=${termId}`)
      .then(r => r.json())
      .then(data => {
        if (data.success && Array.isArray(data.data)) {
          allWeeks = data.data;
          // Sort weeks by week_id ascending (earliest first)
          allWeeks.sort((a, b) => a.week_id - b.week_id);
          populateWeekDropdowns();
        }
      })
      .catch(err => console.error('Failed to load weeks:', err));
  }

  function populateWeekDropdowns() {
    const fromSel = document.getElementById('studentTrackingFromWeek');
    const toSel = document.getElementById('studentTrackingToWeek');
    if (!fromSel || !toSel) return;

    fromSel.innerHTML = '<option value="">Select week…</option>';
    toSel.innerHTML = '<option value="">Select week…</option>';

    allWeeks.forEach(w => {
      const optFrom = document.createElement('option');
      optFrom.value = w.week_id;
      optFrom.textContent = w.label || `Week ${w.week_id}`;
      fromSel.appendChild(optFrom);

      const optTo = document.createElement('option');
      optTo.value = w.week_id;
      optTo.textContent = w.label || `Week ${w.week_id}`;
      toSel.appendChild(optTo);
    });

    if (allWeeks.length > 0) {
      fromSel.value = allWeeks[0].week_id;  // First week
      toSel.value = allWeeks[allWeeks.length - 1].week_id;  // Last week
    }
  }

  function loadStudents(yearLevel) {
    const sel = document.getElementById('studentTrackingStudentFilter');
    if (!sel) return;

    sel.innerHTML = '<option value="all">All Students in Year</option>';
    allStudents = [];

    if (!yearLevel) return;

    fetch(`php/get_students_by_year.php?year_level=${yearLevel}`)
      .then(r => r.json())
      .then(data => {
        if (data.success && Array.isArray(data.students)) {
          allStudents = data.students;
          allStudents.forEach(s => {
            const opt = document.createElement('option');
            opt.value = s.student_id;
            opt.textContent = `${s.full_name} (${s.student_code || 'MG' + s.student_id})`;
            sel.appendChild(opt);
          });
        }
      })
      .catch(err => console.error('Failed to load students:', err));
  }

  function loadCourses(yearLevel) {
    const sel = document.getElementById('studentTrackingSubjectFilter');
    if (!sel) return;

    sel.innerHTML = '<option value="all">All Subjects</option>';
    allCourses = [];

    if (!yearLevel) return;

    fetch(`php/get_courses.php?year_level=${yearLevel}`)
      .then(r => r.json())
      .then(data => {
        if (data.success && Array.isArray(data.data)) {
          allCourses = data.data;
          allCourses.forEach(c => {
            const opt = document.createElement('option');
            opt.value = c.course_id;
            opt.textContent = `${c.course_name} (${c.subject_code || ''})`;
            sel.appendChild(opt);
          });
        }
      })
      .catch(err => console.error('Failed to load courses:', err));
  }

  function setupEventListeners() {
    const yearSel = document.getElementById('studentTrackingYearFilter');
    const termSel = document.getElementById('studentTrackingTermFilter');
    const exportBtn = document.getElementById('exportStudentTrackingReport');
    const viewBtn = document.getElementById('viewStudentTrackingReport');
    const closeBtn = document.getElementById('closeStudentTrackingReport');

    if (yearSel) {
      yearSel.addEventListener('change', () => {
        const year = yearSel.value;
        if (year) {
          loadStudents(year);
          loadCourses(year);
        } else {
          document.getElementById('studentTrackingStudentFilter').innerHTML = '<option value="all">All Students in Year</option>';
          document.getElementById('studentTrackingSubjectFilter').innerHTML = '<option value="all">All Subjects</option>';
        }
      });
    }

    if (termSel) {
      termSel.addEventListener('change', () => {
        const termId = termSel.value;
        loadWeeks(termId);
      });
    }

    if (exportBtn) {
      exportBtn.addEventListener('click', exportReport);
    }

    if (viewBtn) {
      viewBtn.addEventListener('click', viewReport);
    }

    if (closeBtn) {
      closeBtn.addEventListener('click', closeReport);
    }
  }

  function exportReport() {
    const statusDiv = document.getElementById('studentTrackingStatus');
    
    const yearLevel = document.getElementById('studentTrackingYearFilter').value;
    const studentId = document.getElementById('studentTrackingStudentFilter').value;
    const courseId = document.getElementById('studentTrackingSubjectFilter').value;
    const termId = document.getElementById('studentTrackingTermFilter').value;
    const weekFrom = document.getElementById('studentTrackingFromWeek').value;
    const weekTo = document.getElementById('studentTrackingToWeek').value;

    if (!yearLevel) {
      showStatus(statusDiv, 'error', 'Please select a year level');
      return;
    }

    const params = new URLSearchParams();
    params.append('year_level', yearLevel);
    
    if (studentId && studentId !== 'all') {
      params.append('student_id', studentId);
    }
    
    if (courseId && courseId !== 'all') {
      params.append('course_id', courseId);
    }
    
    if (termId) {
      params.append('term_id', termId);
    }
    
    if (weekFrom) {
      params.append('week_id_from', weekFrom);
    }
    
    if (weekTo) {
      params.append('week_id_to', weekTo);
    }

    showStatus(statusDiv, 'info', '📥 Generating Excel file...');

    const url = `php/export_student_tracking.php?${params.toString()}`;
    window.location.href = url;

    setTimeout(() => {
      showStatus(statusDiv, 'success', '✅ Excel file generated successfully');
      setTimeout(() => {
        statusDiv.textContent = '';
        statusDiv.className = 'status';
      }, 3000);
    }, 1000);
  }

  function showStatus(div, type, message) {
    if (!div) return;
    div.textContent = message;
    div.className = 'status ' + type;
  }

  async function viewReport() {
    const statusDiv = document.getElementById('studentTrackingStatus');
    const displayDiv = document.getElementById('studentTrackingReportDisplay');
    const contentDiv = document.getElementById('studentTrackingReportContent');
    
    const yearLevel = document.getElementById('studentTrackingYearFilter').value;
    const studentId = document.getElementById('studentTrackingStudentFilter').value;
    const courseId = document.getElementById('studentTrackingSubjectFilter').value;
    const termId = document.getElementById('studentTrackingTermFilter').value;
    const weekFrom = document.getElementById('studentTrackingFromWeek').value;
    const weekTo = document.getElementById('studentTrackingToWeek').value;

    if (!yearLevel) {
      showStatus(statusDiv, 'error', 'Please select a year level');
      return;
    }

    const params = new URLSearchParams();
    params.append('year_level', yearLevel);
    
    if (studentId && studentId !== 'all') {
      params.append('student_id', studentId);
    }
    
    if (courseId && courseId !== 'all') {
      params.append('course_id', courseId);
    }
    
    if (termId) {
      params.append('term_id', termId);
    }
    
    if (weekFrom) {
      params.append('week_id_from', weekFrom);
    }
    
    if (weekTo) {
      params.append('week_id_to', weekTo);
    }

    showStatus(statusDiv, 'info', '📊 Loading report...');

    try {
      const response = await fetch(`php/get_student_tracking_report.php?${params.toString()}`);
      const data = await response.json();

      if (!data.success) {
        throw new Error(data.error || 'Failed to load report');
      }

      renderReport(data.data, contentDiv);
      displayDiv.style.display = 'block';
      statusDiv.textContent = '';
      statusDiv.className = 'status';

      // Scroll to report
      displayDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });

    } catch (err) {
      showStatus(statusDiv, 'error', err.message || 'Failed to load report');
    }
  }

  function closeReport() {
    const displayDiv = document.getElementById('studentTrackingReportDisplay');
    displayDiv.style.display = 'none';
  }

  function renderReport(students, container) {
    if (!students || students.length === 0) {
      container.innerHTML = '<div style="padding:20px; text-align:center; color:var(--muted);">No attendance data found</div>';
      return;
    }

    let html = '';

    students.forEach((student, index) => {
      const subjects = Object.values(student.subjects || {});
      
      if (subjects.length === 0) {
        return; // Skip students with no data
      }

      // Student Card
      html += `
        <div style="margin-bottom:30px; padding:20px; background:var(--surface-1); border:1px solid var(--card-border); border-radius:12px;">
          <!-- Student Header -->
          <div style="display:flex; justify-content:space-between; align-items:start; margin-bottom:20px; padding-bottom:16px; border-bottom:2px solid var(--card-border);">
            <div>
              <h4 style="margin:0 0 6px; font-size:1.2rem; font-weight:700;">${escapeHtml(student.student_name)}</h4>
              ${student.student_code ? `<div style="font-size:0.9rem; color:var(--muted);">ID: ${escapeHtml(student.student_code)}</div>` : ''}
            </div>
            <div style="text-align:right;">
              <div style="font-size:2rem; font-weight:700; color:${student.totals.attendance_rate >= 75 ? 'var(--success)' : student.totals.attendance_rate >= 50 ? 'var(--warning)' : 'var(--danger)'};">
                ${student.totals.attendance_rate}%
              </div>
              <div style="font-size:0.85rem; color:var(--muted);">Attendance Rate</div>
            </div>
          </div>

          <!-- Overall Stats -->
          <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(120px, 1fr)); gap:12px; margin-bottom:20px;">
            <div style="padding:12px; background:rgba(var(--success-rgb), 0.1); border:1px solid rgba(var(--success-rgb), 0.3); border-radius:8px; text-align:center;">
              <div style="font-size:1.5rem; font-weight:700; color:var(--success);">${student.totals.present}</div>
              <div style="font-size:0.8rem; color:var(--muted); margin-top:4px;">Present</div>
            </div>
            <div style="padding:12px; background:rgba(var(--danger-rgb), 0.1); border:1px solid rgba(var(--danger-rgb), 0.3); border-radius:8px; text-align:center;">
              <div style="font-size:1.5rem; font-weight:700; color:var(--danger);">${student.totals.absent}</div>
              <div style="font-size:0.8rem; color:var(--muted); margin-top:4px;">Absent</div>
            </div>
            <div style="padding:12px; background:rgba(var(--warning-rgb), 0.1); border:1px solid rgba(var(--warning-rgb), 0.3); border-radius:8px; text-align:center;">
              <div style="font-size:1.5rem; font-weight:700; color:var(--warning);">${student.totals.excused}</div>
              <div style="font-size:0.8rem; color:var(--muted); margin-top:4px;">Excused</div>
            </div>
            <div style="padding:12px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:8px; text-align:center;">
              <div style="font-size:1.5rem; font-weight:700; color:var(--text);">${student.totals.total}</div>
              <div style="font-size:0.8rem; color:var(--muted); margin-top:4px;">Total Classes</div>
            </div>
          </div>

          <!-- Subjects -->
          ${subjects.map(subject => renderSubject(subject)).join('')}
        </div>
      `;
    });

    container.innerHTML = html;
  }

  function renderSubject(subject) {
    const weeks = Object.values(subject.weeks || {});
    if (weeks.length === 0) return '';

    const totalClasses = subject.totals.total;
    const attendanceRate = totalClasses > 0 ? Math.round((subject.totals.present / totalClasses) * 100) : 0;

    let html = `
      <div style="margin-top:20px; padding:16px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:10px;">
        <!-- Subject Header -->
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--card-border);">
          <div>
            <h5 style="margin:0 0 4px; font-size:1rem; font-weight:700;">${escapeHtml(subject.course_name)}</h5>
            <div style="font-size:0.85rem; color:var(--muted);">${escapeHtml(subject.subject_code)}</div>
          </div>
          <div style="display:flex; gap:12px; align-items:center;">
            <div style="text-align:right;">
              <div style="font-size:1.3rem; font-weight:700; color:${attendanceRate >= 75 ? 'var(--success)' : attendanceRate >= 50 ? 'var(--warning)' : 'var(--danger)'};">
                ${attendanceRate}%
              </div>
            </div>
            <div style="font-size:0.75rem; color:var(--muted); text-align:right;">
              <div>✓ ${subject.totals.present}</div>
              <div>✗ ${subject.totals.absent}</div>
              <div>⚠ ${subject.totals.excused}</div>
            </div>
          </div>
        </div>

        <!-- Week Grid -->
        <div style="display:grid; gap:8px;">
    `;

    weeks.forEach(week => {
      const days = week.days || {};
      const daysHtml = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu'].map(day => {
        const statuses = days[day] || [];
        if (statuses.length === 0) {
          return `<div style="padding:6px; text-align:center; background:var(--surface-1); border:1px solid var(--card-border); border-radius:6px; font-size:0.75rem; color:var(--muted);">—</div>`;
        }

        // Show status badge(s)
        const badges = statuses.map(status => {
          let color = 'var(--muted)';
          let icon = '—';
          if (status === 'PRESENT') {
            color = 'var(--success)';
            icon = '✓';
          } else if (status === 'ABSENT') {
            color = 'var(--danger)';
            icon = '✗';
          } else if (status === 'EXCUSED') {
            color = 'var(--warning)';
            icon = '⚠';
          }
          return `<span style="color:${color}; font-weight:700;">${icon}</span>`;
        }).join(' ');

        return `<div style="padding:6px; text-align:center; background:var(--surface-1); border:1px solid var(--card-border); border-radius:6px; font-size:0.85rem;">${badges}</div>`;
      }).join('');

      html += `
        <div style="display:grid; grid-template-columns:120px repeat(5, 1fr); gap:6px; align-items:center; padding:8px; background:var(--surface-1); border-radius:8px;">
          <div style="font-size:0.85rem; font-weight:600; color:var(--text);">${escapeHtml(week.label)}</div>
          ${daysHtml}
        </div>
      `;
    });

    html += `
        </div>
      </div>
    `;

    return html;
  }

  function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();