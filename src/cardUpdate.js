(function () {
  const form = document.getElementById("cardForm");
  const textInputs = form.querySelectorAll("input:not([type='hidden'])");
  const selects = form.querySelectorAll("select");
  const editBtn = document.getElementById("editBtn");            // only exists for managers
  const submitBtn = document.getElementById("submitBtn");
  const editImgBtn = document.getElementById("editImage");
  const imagePanel = document.getElementById("imagePanel");      // only exists for managers
  const imageEl = document.getElementById("cardImage");
  const noImageEl = document.getElementById("noImage");
  const statusEl = document.getElementById("formStatus");
  const priceInput = form.elements["price"];
  const gradeSelect = form.elements["grade"];
  const conditionSelect = form.elements["condition"];

  let editing = false;
  let scanner = null;

  function setStatus(message, isError) {
    statusEl.textContent = message || "";
    statusEl.style.color = isError ? "crimson" : "";
  }

  function formatPrice() {
    const n = parseFloat(priceInput.value);
    if (!isNaN(n)) {
      priceInput.value = n.toFixed(2);
    }
  }

  // A graded card has a grade and no raw condition; a raw card has a condition and no grade.
  function syncGradeCondition(userChanged) {
    if (gradeSelect.value !== "") {
      conditionSelect.value = "";
      conditionSelect.disabled = true;
    } else {
      conditionSelect.disabled = !editing;
      if (userChanged && conditionSelect.value === "") {
        conditionSelect.value = "Near Mint";
      }
    }
  }

  // ---- Image: Edit Image opens the camera, and a picture replaces the card's photo ----

  // The camera takes the picture's place while it is open, and the picture comes back when it closes
  function updateImageVisibility() {
    const cameraOpen = imagePanel && !imagePanel.hidden;
    const hasImage = !!imageEl.getAttribute("src");

    imageEl.hidden = cameraOpen || !hasImage;
    noImageEl.hidden = cameraOpen || hasImage;
  }

  function closeImagePanel() {
    if (imagePanel) {
      imagePanel.hidden = true;
      updateImageVisibility();
    }
    if (scanner) {
      scanner.stopCamera();
    }
    if (editImgBtn) {
      editImgBtn.textContent = "Edit Image";
    }
  }

  function showImage(url) {
    // Same address the page builds on load: the site address followed by the stored path
    imageEl.src = ((form.dataset.mainUrl || "") + url).replace(/\\/g, "/");
    updateImageVisibility();   // stays hidden while the camera is still showing the new photo
  }

  // Sends the picture to update-image with replace=1: every card with this name and set number
  // gets it, and the old photo files nobody uses any more are deleted.
  async function replaceImage(blob) {
    const body = new FormData();
    body.append("image", blob, "scan.jpg");
    // The values saved in the database, not whatever is typed in the form right now
    body.append("name", form.dataset.savedName);
    body.append("set_num", form.dataset.savedSetNum);
    body.append("replace", "1");

    try {
      const res = await fetch("api/cards/update-image", {
        method: "POST",
        body,
        credentials: "same-origin"
      });

      if (res.status === 401) {
        window.location.href = "login.php?page=login";
        return;
      }

      const text = await res.text();
      let data;
      try {
        data = JSON.parse(text);
      } catch {
        return `Photo not saved: unexpected response from the server (status ${res.status}).`;
      }

      if (!res.ok || !data.success) {
        return "Photo not saved: " + (data.message || "the upload failed.");
      }

      showImage(data.image_url);
      if (editImgBtn) {
        editImgBtn.textContent = "Done";
      }
      return data.replaced
        ? `Photo replaced on ${data.cards_updated} card(s).`
        : `Photo saved on ${data.cards_updated} card(s).`;
    } catch (err) {
      return "Photo not saved: " + err.message;
    }
  }

  // ---- Locked / editing ----

  function lockForm() {
    editing = false;
    textInputs.forEach(input => input.readOnly = true);
    selects.forEach(select => select.disabled = true);
    submitBtn.classList.add("invisible");
    if (editBtn) editBtn.classList.remove("invisible");
    if (editImgBtn) editImgBtn.classList.add("invisible");
    closeImagePanel();
  }

  function startEditing() {
    editing = true;
    textInputs.forEach(input => input.readOnly = false);
    selects.forEach(select => select.disabled = false);
    syncGradeCondition(false);
    textInputs[0].focus();
    if (editBtn) editBtn.classList.add("invisible");
    submitBtn.classList.remove("invisible");
    if (editImgBtn) editImgBtn.classList.remove("invisible");
    setStatus("");
  }

  priceInput.addEventListener("blur", formatPrice);
  gradeSelect.addEventListener("change", () => syncGradeCondition(true));

  if (editBtn) {
    editBtn.addEventListener("click", startEditing);
  }

  if (editImgBtn) {
    editImgBtn.addEventListener("click", () => {
      if (!imagePanel) {
        return;
      }

      // Second click closes the camera again
      if (!imagePanel.hidden) {
        closeImagePanel();
        return;
      }

      imagePanel.hidden = false;
      updateImageVisibility();
      editImgBtn.textContent = "Close Camera";
      if (scanner) {
        scanner.startCamera();   // starts right away; the browser asks for permission once
      }
    });
  }

  // scanner.js is loaded with `defer`, so it is ready by DOMContentLoaded
  document.addEventListener("DOMContentLoaded", () => {
    if (!imagePanel || typeof initScanner !== "function") {
      return;
    }

    scanner = initScanner({
      read: false,                       // photo only: this card is already known
      onPhoto: ({ blob }) => replaceImage(blob)
    });
  });

  // ---- Save ----

  form.addEventListener("submit", async (e) => {
    e.preventDefault();

    const val = (name) => form.elements[name].value.trim();
    const graded = gradeSelect.value !== "";

    const data = {
      name:      val("name"),
      price:     parseFloat(val("price")),
      set:       val("set"),
      set_num:   val("set_num"),
      printing:  val("printing") === "" ? null : val("printing"),
      condition: graded || val("condition") === "" ? null : val("condition"),
      grade:     graded ? val("grade") : null,
      lang:      val("language")
    };

    if (!data.name || !data.set || !data.set_num || !data.lang) {
      setStatus("Name, set, set number and language can't be empty.", true);
      return;
    }
    if (isNaN(data.price) || data.price < 0) {
      setStatus("Enter a price of 0 or more.", true);
      return;
    }

    setStatus("Saving...");

    try {
      const response = await fetch(form.getAttribute("action"), {
        method: "PUT",
        headers: {
          "Content-Type": "application/json",
          "Accept": "application/json"
        },
        credentials: "same-origin",
        body: JSON.stringify(data)
      });

      if (response.status === 401) {
        window.location.href = "login.php?page=login";
        return;
      }

      const result = await response.json();

      if (result.success) {
        // Photo uploads match on the values now stored in the database
        form.dataset.savedName = data.name;
        form.dataset.savedSetNum = data.set_num;
        formatPrice();
        lockForm();
        setStatus("Saved.");
      } else {
        setStatus(result.message || "Update failed.", true);
      }
    } catch (err) {
      setStatus("Network error: " + err.message, true);
    }
  });

  // Start locked and formatted, and re-lock if restored from the back/forward cache
  formatPrice();
  lockForm();
  window.addEventListener("pageshow", lockForm);
})();