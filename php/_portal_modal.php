<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function platform_can_create_portal(): bool
{
    $u = auth_current_user();
    if (!$u) {
        return false;
    }
    return (string)($u['role'] ?? '') === 'admin';
}

function render_create_portal_button(string $extraClass = ''): void
{
    if (!platform_can_create_portal()) {
        return;
    }
    $cls = trim('btn ' . $extraClass);
    echo '<button id="openCreatePortalBtn" class="' . h($cls) . '" type="button">+ New Portal</button>';
}

function render_create_portal_modal(): void
{
    if (!platform_can_create_portal()) {
        return;
    }
    $selectAction = h(base_url('select_portal.php'));
    $csrf = h(platform_csrf_token());
    ?>
  <div id="createPortalModal" class="modal stack-top" role="dialog" aria-modal="true" aria-labelledby="createPortalModalTitle" aria-hidden="true">
    <div class="modal-backdrop" data-create-portal-close></div>
    <div class="modal-card" style="max-width:520px; width:100%;">
      <div class="modal-header">
        <h3 id="createPortalModalTitle">Create New Portal</h3>
      </div>
      <form id="createPortalForm" class="form" autocomplete="off">
        <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
          <p class="muted" style="margin:0; font-size:0.9rem;">
            Automatically clones <code>dm_portal/</code> into a new portal folder, registers it in the database, and seeds its initial academic year, terms, and evaluation categories.
          </p>

          <div class="field" style="margin:0;">
            <label for="newPortalName">Portal / Program Name</label>
            <input id="newPortalName" name="portal_name" type="text" required maxlength="120" placeholder="e.g., Computer Science" />
          </div>

          <div class="field" style="margin:0;">
            <label for="newPortalCode">Portal Code / Folder Name</label>
            <input id="newPortalCode" name="portal_code" type="text" required maxlength="31" pattern="[a-z][a-z0-9_]{1,30}" placeholder="e.g., computer_science" />
            <small id="newPortalFolderPreview" class="muted">Folder to be created: <code>&lt;code&gt;_portal/</code></small>
          </div>

          <div class="field" style="margin:0;">
            <label for="newPortalYear">Initial Academic Year</label>
            <input id="newPortalYear" name="academic_year" type="text" required maxlength="50" value="2026-2027" placeholder="e.g., 2026-2027" />
          </div>

          <div id="createPortalStatus" class="status" role="status" aria-live="polite"></div>

          <div id="createPortalCreatedBox" style="display:none; padding:12px; border-radius:10px; border:1px solid rgba(34,197,94,0.35); background:rgba(34,197,94,0.1);">
            <div id="createPortalCreatedText" style="margin-bottom:10px; font-weight:600;"></div>
            <button id="enterCreatedPortalBtn" class="btn btn-small" type="button">Open New Portal</button>
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-create-portal-close>Cancel</button>
          <button id="createPortalSubmitBtn" class="btn" type="submit">Create Portal</button>
        </div>
      </form>
      <form id="switchCreatedPortalForm" method="POST" action="<?php echo $selectAction; ?>" style="display:none;">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>" />
        <input id="switchCreatedPortalId" type="hidden" name="portal_id" value="" />
      </form>
    </div>
  </div>
    <?php
}

function render_edit_portal_modal(): void
{
    if (!platform_can_create_portal()) {
        return;
    }
    ?>
  <div id="editPortalModal" class="modal stack-top" role="dialog" aria-modal="true" aria-labelledby="editPortalModalTitle" aria-hidden="true">
    <div class="modal-backdrop" data-edit-portal-close></div>
    <div class="modal-card" style="max-width:520px; width:100%;">
      <div class="modal-header">
        <h3 id="editPortalModalTitle">Edit Portal</h3>
      </div>
      <form id="editPortalForm" class="form" autocomplete="off">
        <input id="editPortalId" type="hidden" name="portal_id" value="" />
        <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
          <div class="field" style="margin:0;">
            <label for="editPortalName">Portal / Program Name</label>
            <input id="editPortalName" name="portal_name" type="text" required maxlength="120" placeholder="e.g., Business Administration (Gestion)" />
          </div>

          <div class="field" style="margin:0;">
            <label for="editPortalCode">Portal Code / Folder Name</label>
            <input id="editPortalCode" name="portal_code" type="text" required maxlength="31" pattern="[a-z][a-z0-9_]{1,30}" placeholder="e.g., jestiun" />
            <small id="editPortalFolderPreview" class="muted">Folder: <code>&lt;code&gt;_portal/</code> (changing the code renames the portal folder automatically)</small>
          </div>

          <label class="chk" style="display:flex; align-items:center; gap:8px; cursor:pointer;">
            <input id="editPortalActive" type="checkbox" name="is_active" value="1" />
            <span>Active (visible and accessible to assigned users)</span>
          </label>

          <div id="editPortalStatus" class="status" role="status" aria-live="polite"></div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-edit-portal-close>Cancel</button>
          <button id="editPortalSubmitBtn" class="btn" type="submit">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
    <?php
}

function render_delete_portal_modal(): void
{
    if (!platform_can_create_portal()) {
        return;
    }
    ?>
  <div id="deletePortalModal" class="modal stack-top" role="dialog" aria-modal="true" aria-labelledby="deletePortalModalTitle" aria-hidden="true">
    <div class="modal-backdrop" data-delete-portal-close></div>
    <div class="modal-card" style="max-width:520px; width:100%;">
      <div class="modal-header">
        <h3 id="deletePortalModalTitle">Delete Portal</h3>
      </div>
      <form id="deletePortalForm" class="form" autocomplete="off">
        <input id="deletePortalId" type="hidden" name="portal_id" value="" />
        <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
          <div style="padding:12px; border-radius:10px; border:1px solid rgba(239,68,68,0.4); background:rgba(239,68,68,0.12); color:#fecaca; font-size:0.9rem; line-height:1.5;">
            <strong>Permanent action:</strong> Deleting <strong id="deletePortalSummaryName">this portal</strong> permanently removes all its courses, doctors, students, schedules, attendance, grades, uploaded files, and its <code><span id="deletePortalSummaryFolder"></span>_portal/</code> folder.
          </div>

          <div class="field" style="margin:0;">
            <label for="deletePortalConfirmCode">Type <code id="deletePortalExpectedCode"></code> to confirm deletion</label>
            <input id="deletePortalConfirmCode" name="confirm_code" type="text" required autocomplete="off" placeholder="Enter portal code" />
          </div>

          <div id="deletePortalStatus" class="status" role="status" aria-live="polite"></div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-secondary" type="button" data-delete-portal-close>Cancel</button>
          <button id="deletePortalSubmitBtn" class="btn btn-danger" type="submit">Delete Portal Forever</button>
        </div>
      </form>
    </div>
  </div>
    <?php
}
