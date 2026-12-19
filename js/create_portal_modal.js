(function () {
  "use strict";

  function normalizeCode(raw) {
    let s = String(raw || "").toLowerCase().replace(/[^a-z0-9_]+/g, "_").replace(/^_+|_+$/g, "");
    if (s && !/^[a-z]/.test(s)) {
      s = "p_" + s;
    }
    if (s.endsWith("_portal")) {
      s = s.slice(0, -7).replace(/^_+|_+$/g, "");
    }
    return s.slice(0, 31);
  }

  function resolveRootEndpoint(relPath) {
    const base = String(window.PLATFORM_BASE_URL || "").replace(/\/+$/, "");
    return (base ? base + "/" : "/") + relPath.replace(/^\/+/, "");
  }

  function getCsrf() {
    return String(window.PLATFORM_CSRF_TOKEN || document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "");
  }

  // ── Create New Portal Modal ────────────────────────────────────────────────
  const openBtn = document.getElementById("openCreatePortalBtn");
  const modal = document.getElementById("createPortalModal");
  if (openBtn && modal) {
    const form = document.getElementById("createPortalForm");
    const nameInput = document.getElementById("newPortalName");
    const codeInput = document.getElementById("newPortalCode");
    const yearInput = document.getElementById("newPortalYear");
    const previewEl = document.getElementById("newPortalFolderPreview");
    const statusEl = document.getElementById("createPortalStatus");
    const submitBtn = document.getElementById("createPortalSubmitBtn");
    const createdBox = document.getElementById("createPortalCreatedBox");
    const createdText = document.getElementById("createPortalCreatedText");
    const enterBtn = document.getElementById("enterCreatedPortalBtn");
    const switchForm = document.getElementById("switchCreatedPortalForm");
    const switchIdInput = document.getElementById("switchCreatedPortalId");

    let codeEditedManually = false;
    let createdInSession = false;

    function updatePreview() {
      const code = normalizeCode(codeInput.value);
      previewEl.textContent = "Folder to be created: " + (code ? code + "_portal/" : "<code>_portal/");
    }

    function setStatus(msg, ok) {
      statusEl.textContent = msg || "";
      statusEl.style.color = msg ? (ok ? "#86efac" : "#fca5a5") : "";
    }

    function openModal() {
      codeEditedManually = false;
      createdInSession = false;
      form.reset();
      if (yearInput && !yearInput.value) {
        yearInput.value = "2026-2027";
      }
      createdBox.style.display = "none";
      setStatus("", true);
      updatePreview();
      modal.classList.add("open");
      modal.setAttribute("aria-hidden", "false");
      setTimeout(() => nameInput && nameInput.focus(), 40);
    }

    function closeModal() {
      modal.classList.remove("open");
      modal.setAttribute("aria-hidden", "true");
      if (createdInSession && window.location.pathname.endsWith("/select_portal.php")) {
        window.location.reload();
      }
    }

    openBtn.addEventListener("click", openModal);
    modal.querySelectorAll("[data-create-portal-close]").forEach((el) => {
      el.addEventListener("click", closeModal);
    });
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && modal.classList.contains("open")) {
        closeModal();
      }
    });

    nameInput.addEventListener("input", () => {
      if (!codeEditedManually) {
        codeInput.value = normalizeCode(nameInput.value);
        updatePreview();
      }
    });

    codeInput.addEventListener("input", () => {
      codeEditedManually = true;
      updatePreview();
    });

    enterBtn.addEventListener("click", () => {
      if (switchForm && switchIdInput && switchIdInput.value) {
        switchForm.submit();
      }
    });

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const portalName = String(nameInput.value || "").trim();
      const portalCode = normalizeCode(codeInput.value);
      const academicYear = String(yearInput.value || "").trim() || "2026-2027";

      if (!portalName) {
        setStatus("Please enter a portal name.", false);
        return;
      }
      if (!/^[a-z][a-z0-9_]{1,30}$/.test(portalCode)) {
        setStatus("Code must start with a letter and be 2-31 chars (a-z, 0-9, _).", false);
        return;
      }

      codeInput.value = portalCode;
      updatePreview();
      createdBox.style.display = "none";
      setStatus("Cloning dm_portal and provisioning database...", true);
      submitBtn.disabled = true;

      try {
        const fd = new FormData();
        fd.append("portal_name", portalName);
        fd.append("portal_code", portalCode);
        fd.append("academic_year", academicYear);
        const csrf = getCsrf();
        if (csrf) {
          fd.append("csrf_token", csrf);
        }

        const resp = await fetch(resolveRootEndpoint("php/create_portal.php"), {
          method: "POST",
          body: fd,
          credentials: "same-origin",
        });
        const payload = await resp.json().catch(() => null);
        if (!resp.ok || !payload || !payload.success || !payload.data) {
          const err = (payload && (payload.error || payload.message)) || ("Failed with HTTP " + resp.status);
          setStatus(err, false);
          return;
        }

        const created = payload.data;
        createdInSession = true;
        setStatus("Portal created cleanly!", true);
        createdText.textContent = "Created \"" + created.portal_name + "\" in " + created.folder + "/ (Portal #" + created.portal_id + ").";
        switchIdInput.value = String(created.portal_id || "");
        createdBox.style.display = "block";
      } catch (err) {
        setStatus(err && err.message ? err.message : "Failed to create portal.", false);
      } finally {
        submitBtn.disabled = false;
      }
    });
  }

  // ── Edit Existing Portal Modal ─────────────────────────────────────────────
  const editModal = document.getElementById("editPortalModal");
  if (editModal) {
    const editForm = document.getElementById("editPortalForm");
    const editIdInput = document.getElementById("editPortalId");
    const editNameInput = document.getElementById("editPortalName");
    const editCodeInput = document.getElementById("editPortalCode");
    const editActiveInput = document.getElementById("editPortalActive");
    const editPreviewEl = document.getElementById("editPortalFolderPreview");
    const editStatusEl = document.getElementById("editPortalStatus");
    const editSubmitBtn = document.getElementById("editPortalSubmitBtn");

    function updateEditPreview() {
      const code = normalizeCode(editCodeInput.value);
      editPreviewEl.textContent = "Folder: " + (code ? code + "_portal/" : "<code>_portal/") + " (changing the code renames the portal folder automatically)";
    }

    function setEditStatus(msg, ok) {
      editStatusEl.textContent = msg || "";
      editStatusEl.style.color = msg ? (ok ? "#86efac" : "#fca5a5") : "";
    }

    function openEditModal(btn) {
      editIdInput.value = btn.getAttribute("data-portal-id") || "";
      editNameInput.value = btn.getAttribute("data-portal-name") || "";
      editCodeInput.value = btn.getAttribute("data-portal-code") || "";
      editActiveInput.checked = (btn.getAttribute("data-portal-active") || "1") === "1";
      setEditStatus("", true);
      updateEditPreview();
      editModal.classList.add("open");
      editModal.setAttribute("aria-hidden", "false");
      setTimeout(() => editNameInput && editNameInput.focus(), 40);
    }

    function closeEditModal() {
      editModal.classList.remove("open");
      editModal.setAttribute("aria-hidden", "true");
    }

    document.querySelectorAll(".js-edit-portal-btn").forEach((btn) => {
      btn.addEventListener("click", () => openEditModal(btn));
    });
    editModal.querySelectorAll("[data-edit-portal-close]").forEach((el) => {
      el.addEventListener("click", closeEditModal);
    });
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && editModal.classList.contains("open")) {
        closeEditModal();
      }
    });
    editCodeInput.addEventListener("input", updateEditPreview);

    editForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      const portalId = String(editIdInput.value || "").trim();
      const portalName = String(editNameInput.value || "").trim();
      const portalCode = normalizeCode(editCodeInput.value);
      const isActive = editActiveInput.checked ? "1" : "0";

      if (!portalId || !portalName) {
        setEditStatus("Portal name is required.", false);
        return;
      }
      if (!/^[a-z][a-z0-9_]{1,30}$/.test(portalCode)) {
        setEditStatus("Code must start with a letter and be 2-31 chars (a-z, 0-9, _).", false);
        return;
      }

      editCodeInput.value = portalCode;
      updateEditPreview();
      setEditStatus("Saving changes...", true);
      editSubmitBtn.disabled = true;

      try {
        const fd = new FormData();
        fd.append("portal_id", portalId);
        fd.append("portal_name", portalName);
        fd.append("portal_code", portalCode);
        fd.append("is_active", isActive);
        const csrf = getCsrf();
        if (csrf) {
          fd.append("csrf_token", csrf);
        }

        const resp = await fetch(resolveRootEndpoint("php/update_portal.php"), {
          method: "POST",
          body: fd,
          credentials: "same-origin",
        });
        const payload = await resp.json().catch(() => null);
        if (!resp.ok || !payload || !payload.success || !payload.data) {
          const err = (payload && (payload.error || payload.message)) || ("Failed with HTTP " + resp.status);
          setEditStatus(err, false);
          return;
        }

        setEditStatus("Portal updated cleanly! Refreshing...", true);
        setTimeout(() => window.location.reload(), 300);
      } catch (err) {
        setEditStatus(err && err.message ? err.message : "Failed to update portal.", false);
      } finally {
        editSubmitBtn.disabled = false;
      }
    });
  }

  // ── Delete Existing Portal Modal ───────────────────────────────────────────
  const deleteModal = document.getElementById("deletePortalModal");
  if (deleteModal) {
    const deleteForm = document.getElementById("deletePortalForm");
    const deleteIdInput = document.getElementById("deletePortalId");
    const deleteNameEl = document.getElementById("deletePortalSummaryName");
    const deleteFolderEl = document.getElementById("deletePortalSummaryFolder");
    const deleteExpectedEl = document.getElementById("deletePortalExpectedCode");
    const deleteConfirmInput = document.getElementById("deletePortalConfirmCode");
    const deleteStatusEl = document.getElementById("deletePortalStatus");
    const deleteSubmitBtn = document.getElementById("deletePortalSubmitBtn");
    let expectedCode = "";

    function setDeleteStatus(msg, ok) {
      deleteStatusEl.textContent = msg || "";
      deleteStatusEl.style.color = msg ? (ok ? "#86efac" : "#fca5a5") : "";
    }

    function openDeleteModal(btn) {
      expectedCode = String(btn.getAttribute("data-portal-code") || "").trim();
      const portalName = String(btn.getAttribute("data-portal-name") || expectedCode);
      deleteIdInput.value = btn.getAttribute("data-portal-id") || "";
      deleteNameEl.textContent = portalName;
      deleteFolderEl.textContent = expectedCode;
      deleteExpectedEl.textContent = expectedCode;
      deleteConfirmInput.value = "";
      setDeleteStatus("", true);
      deleteModal.classList.add("open");
      deleteModal.setAttribute("aria-hidden", "false");
      setTimeout(() => deleteConfirmInput && deleteConfirmInput.focus(), 40);
    }

    function closeDeleteModal() {
      deleteModal.classList.remove("open");
      deleteModal.setAttribute("aria-hidden", "true");
    }

    document.querySelectorAll(".js-delete-portal-btn").forEach((btn) => {
      btn.addEventListener("click", () => openDeleteModal(btn));
    });
    deleteModal.querySelectorAll("[data-delete-portal-close]").forEach((el) => {
      el.addEventListener("click", closeDeleteModal);
    });
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && deleteModal.classList.contains("open")) {
        closeDeleteModal();
      }
    });

    deleteForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      const portalId = String(deleteIdInput.value || "").trim();
      const confirmCode = String(deleteConfirmInput.value || "").trim();

      if (!portalId || confirmCode !== expectedCode) {
        setDeleteStatus("Please type '" + expectedCode + "' exactly to confirm.", false);
        return;
      }

      setDeleteStatus("Deleting portal and removing folder...", true);
      deleteSubmitBtn.disabled = true;

      try {
        const fd = new FormData();
        fd.append("portal_id", portalId);
        fd.append("confirm_code", confirmCode);
        const csrf = getCsrf();
        if (csrf) {
          fd.append("csrf_token", csrf);
        }

        const resp = await fetch(resolveRootEndpoint("php/delete_portal.php"), {
          method: "POST",
          body: fd,
          credentials: "same-origin",
        });
        const payload = await resp.json().catch(() => null);
        if (!resp.ok || !payload || !payload.success || !payload.data) {
          const err = (payload && (payload.error || payload.message)) || ("Failed with HTTP " + resp.status);
          setDeleteStatus(err, false);
          return;
        }

        setDeleteStatus("Portal deleted! Refreshing...", true);
        setTimeout(() => window.location.reload(), 300);
      } catch (err) {
        setDeleteStatus(err && err.message ? err.message : "Failed to delete portal.", false);
      } finally {
        deleteSubmitBtn.disabled = false;
      }
    });
  }
})();
