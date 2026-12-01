<?php

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/php/_auth.php';
require_once __DIR__ . '/php/_navbar.php';

auth_require_page_access('availability.php');

$u = auth_current_user();
$role = (string)($u['role'] ?? '');

if ($role !== 'admin' && $role !== 'management') {
    auth_require_roles(['teacher']);
}

$doctorId = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
if ($role === 'teacher') {
    $doctorId = (int)($u['doctor_id'] ?? 0);
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Availability Management</title>
  <link rel="stylesheet" href="css/style.css?v=20261119b" />
  <link rel="stylesheet" href="css/availability.css?v=20261213a" />
</head>
<body class="availability-view">
  <?php render_portal_navbar('availability.php'); ?>

  <main class="container container-top">
    <!-- Professional Glass Header -->
    <div class="lectures-header">
      <div class="lectures-header-content">
        <h1 class="lectures-title" id="availabilityTitle">Availability Management</h1>
        <p class="lectures-subtitle" id="availabilitySubtitle">Set your available teaching slots for the active week</p>
      </div>
    </div>

    <!-- Summary Stats -->
    <section class="card" style="margin-bottom:20px;">
      <div style="padding:14px 16px; background:var(--surface-2); border:1px solid var(--card-border); border-radius:8px;">
        <div style="display:flex; gap:20px; flex-wrap:wrap;">
          <div>
            <div class="muted" style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:4px;">Available Slots</div>
            <div style="font-size:1.5rem; font-weight:700;" id="statsAvailableSlots">-</div>
          </div>
          <div>
            <div class="muted" style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:4px;">Not Set</div>
            <div style="font-size:1.5rem; font-weight:700;" id="statsUnavailableSlots">-</div>
          </div>
          <div>
            <div class="muted" style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:4px;">Blocked Periods</div>
            <div style="font-size:1.5rem; font-weight:700;" id="statsBlockedSlots">-</div>
          </div>
          <div>
            <div class="muted" style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:4px;">Availability</div>
            <div style="font-size:1.5rem; font-weight:700; color:var(--accent);" id="statsAvailabilityPercent">-</div>
          </div>
        </div>
      </div>
    </section>

    <!-- Main Availability Card -->
    <section class="card">
      <!-- Enhanced Filter Bar -->
      <div class="availability-controls">
        <div class="availability-filters">
          <div class="field">
            <label for="availabilityWeekSelect" class="field-label">Week</label>
            <select id="availabilityWeekSelect" class="form-control">
              <option value="">Loading weeks…</option>
            </select>
          </div>

          <?php if ($role === 'admin' || $role === 'management'): ?>
          <div class="field">
            <label for="availabilityDoctorSelect" class="field-label">Doctor</label>
            <select id="availabilityDoctorSelect" class="form-control">
              <option value="">All Doctors</option>
            </select>
          </div>
          <?php else: ?>
          <div class="field">
            <label class="field-label">Doctor</label>
            <input type="text" id="availabilityDoctorName" class="form-control" readonly />
          </div>
          <?php endif; ?>
        </div>

        <!-- Action Buttons Grid (2x2) -->
        <div class="availability-actions" style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
          <button id="copyAvailabilityBtn" class="btn btn-secondary" type="button" title="Copy from previous week">
            <span class="btn-label">Copy from Previous</span>
          </button>
          <button id="clearAvailabilityBtn" class="btn btn-danger" type="button" title="Clear all availability for this week">
            <span class="btn-label">Clear Week</span>
          </button>
          <?php if ($role === 'admin' || $role === 'management'): ?>
          <button id="addDoctorAvailabilityBtn" class="btn btn-primary" type="button" title="Add availability for a doctor">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" style="vertical-align:middle; margin-right:4px;">
              <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
            <span class="btn-label">Add Doctor Availability</span>
          </button>
          <button id="addUnavailabilityBtn" class="btn btn-secondary" type="button" title="Add unavailability period">
            <span class="btn-label">Add Unavailability</span>
          </button>
          <?php else: ?>
          <button id="addUnavailabilityBtn" class="btn btn-secondary" type="button" title="Add unavailability period" style="grid-column: span 2;">
            <span class="btn-label">Add Unavailability</span>
          </button>
          <?php endif; ?>
        </div>
      </div>

      <!-- Status Bar -->
      <div class="availability-status-bar">
        <div id="availabilityStatus" class="status" role="status" aria-live="polite"></div>
        <div id="availabilityStats" class="availability-stats"></div>
      </div>

      <!-- Schedule Grid -->
      <div class="schedule-wrap">
        <table class="schedule-grid availability-grid" aria-label="Availability grid">
          <thead>
            <tr>
              <th class="corner">Time Slot</th>
              <th>Sunday</th>
              <th>Monday</th>
              <th>Tuesday</th>
              <th>Wednesday</th>
              <th>Thursday</th>
            </tr>
          </thead>
          <tbody id="availabilityScheduleBody">
            <tr><td colspan="6" class="loading-cell">Loading availability...</td></tr>
          </tbody>
        </table>
      </div>

      <!-- Enhanced Legend -->
      <div class="availability-legend">
        <div class="legend-item">
          <span class="legend-swatch available"></span>
          <span class="legend-label">Available</span>
        </div>
        <div class="legend-item">
          <span class="legend-swatch unavailable"></span>
          <span class="legend-label">Not Set</span>
        </div>
        <div class="legend-item">
          <span class="legend-swatch blocked"></span>
          <span class="legend-label">Blocked Period</span>
        </div>
        <div class="legend-hint">
          Click any slot to toggle availability
        </div>
      </div>
    </section>

    <!-- Unavailability List Section (Admin/Management Only) -->
    <?php if ($role === 'admin' || $role === 'management'): ?>
    <section class="card" id="unavailabilitySection" style="display: none;">
      <h2 style="font-size:1.25rem; font-weight:700; margin:0 0 20px 0; padding-bottom:12px; border-bottom:1px solid var(--card-border);">Unavailability Periods</h2>

      <div id="unavailabilityList" class="unavailability-list">
        <div class="muted">Select a doctor and week to view unavailability periods.</div>
      </div>
    </section>
    <?php endif; ?>
  </main>

  <!-- Doctor List Modal (Admin View) -->
  <div id="availabilityDoctorsModal" class="modal-overlay" role="dialog" aria-labelledby="availabilityDoctorsTitle" aria-hidden="true">
    <div class="modal-box">
      <div class="modal-header">
        <h3 id="availabilityDoctorsTitle" class="modal-title">Available Doctors</h3>
        <button class="btn btn-secondary" type="button" data-close="modal">Close</button>
      </div>
      <div class="modal-body">
        <div id="availabilityDoctorsList" class="doctor-list">
          <div class="muted">Loading...</div>
        </div>
      </div>
    </div>
  </div>

  <!-- Unavailability Modal (All Users) -->
  <div id="unavailabilityModal" class="modal-overlay" role="dialog" aria-labelledby="unavailabilityModalTitle" aria-hidden="true">
    <div class="modal-box">
      <div class="modal-header">
        <h3 id="unavailabilityModalTitle" class="modal-title">Add Unavailability Period</h3>
        <button class="btn btn-secondary" type="button" data-close="modal">Close</button>
      </div>
      <div class="modal-body">
        <form id="unavailabilityForm" class="form">
          <div class="field">
            <label for="unavailDay" class="form-label">Day</label>
            <select id="unavailDay" class="form-control" required>
              <option value="">Select Day</option>
              <option value="Sun">Sunday</option>
              <option value="Mon">Monday</option>
              <option value="Tue">Tuesday</option>
              <option value="Wed">Wednesday</option>
              <option value="Thu">Thursday</option>
            </select>
          </div>

          <div class="field">
            <label for="unavailSlot" class="form-label">Time Slot</label>
            <select id="unavailSlot" class="form-control" required>
              <option value="">Select Time Slot</option>
              <option value="1">Slot 1 • 8:30 AM - 10:00 AM</option>
              <option value="2">Slot 2 • 10:10 AM - 11:30 AM</option>
              <option value="3">Slot 3 • 11:40 AM - 1:00 PM</option>
              <option value="4">Slot 4 • 1:10 PM - 2:40 PM</option>
              <option value="5">Slot 5 • 2:50 PM - 4:20 PM</option>
            </select>
          </div>

          <div class="field">
            <label for="unavailReason" class="form-label">Reason (Optional)</label>
            <textarea id="unavailReason" class="form-control" rows="3" placeholder="e.g., Conference, Medical leave, Personal"></textarea>
          </div>

          <div id="unavailStatus" class="status" role="status" aria-live="polite"></div>

          <div class="modal-actions">
            <button type="button" class="btn btn-secondary" data-close="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">Add Unavailability</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Add Doctor Availability Modal (Admin Only) -->
  <?php if ($role === 'admin' || $role === 'management'): ?>
  <div id="addDoctorAvailabilityModal" class="modal" aria-hidden="true">
    <div class="modal-backdrop" onclick="this.parentElement.classList.remove('open');"></div>
    <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="addDoctorAvailabilityTitle">
      <div class="modal-header">
        <h3 id="addDoctorAvailabilityTitle">Add Doctor Availability</h3>
        <button class="btn btn-small btn-secondary" type="button" onclick="document.getElementById('addDoctorAvailabilityModal').classList.remove('open');">Close</button>
      </div>

      <div class="modal-body">
        <div class="field">
          <label for="addAvailDoctorSelect">Doctor</label>
          <select id="addAvailDoctorSelect" required>
            <option value="">Select a doctor</option>
          </select>
        </div>

        <div class="field">
          <label>Days of Week</label>
          <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; margin-top: 6px;">
            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availDays" value="SUN" />
              <span>Sunday</span>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availDays" value="MON" />
              <span>Monday</span>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availDays" value="TUE" />
              <span>Tuesday</span>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availDays" value="WED" />
              <span>Wednesday</span>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availDays" value="THU" />
              <span>Thursday</span>
            </label>
          </div>
        </div>

        <div class="field">
          <label>Time Slots</label>
          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 6px;">
            <label style="display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availSlots" value="1" />
              <span>Slot 1 — 8:30 AM to 10:00 AM</span>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availSlots" value="2" />
              <span>Slot 2 — 10:10 AM to 11:30 AM</span>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availSlots" value="3" />
              <span>Slot 3 — 11:40 AM to 1:00 PM</span>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availSlots" value="4" />
              <span>Slot 4 — 1:10 PM to 2:40 PM</span>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: var(--surface-2); border: 1px solid var(--card-border); border-radius: 8px; cursor: pointer; transition: background 0.15s ease;">
              <input type="checkbox" name="availSlots" value="5" />
              <span>Slot 5 — 2:50 PM to 4:20 PM</span>
            </label>
          </div>
        </div>

        <div id="addAvailStatus" class="status" role="status" aria-live="polite"></div>
      </div>

      <div class="modal-actions">
        <button type="button" class="btn" onclick="document.getElementById('addDoctorAvailabilityForm')?.dispatchEvent(new Event('submit'));">Add Availability</button>
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('addDoctorAvailabilityModal').classList.remove('open');">Cancel</button>
      </div>

      <form id="addDoctorAvailabilityForm" onsubmit="window.submitAddDoctorAvailability?.(event); return false;" style="display:none;"></form>
    </div>
  </div>
  <?php endif; ?>

  <script>
    window.AVAILABILITY_DOCTOR_ID = <?php echo json_encode($doctorId); ?>;
    window.AVAILABILITY_ROLE = <?php echo json_encode($role); ?>;
    window.AVAILABILITY_IS_ADMIN = <?php echo json_encode($role === 'admin' || $role === 'management'); ?>;
  </script>
  <script src="js/core.js?v=20260425a"></script>
  <script src="js/navbar.js?v=20260425a"></script>
  <script src="js/availability.js?v=20261127a"></script>
  <script>
    window.dmportal?.initNavbar?.({});
    window.dmportal?.initAvailabilityView?.({
      doctorId: window.AVAILABILITY_DOCTOR_ID,
      role: window.AVAILABILITY_ROLE
    });
  </script>
</body>
</html>
