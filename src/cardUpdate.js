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
  const updatePriceBtn = document.getElementById("updatePrice"); // only exists for managers
  const priceDateEl = document.getElementById("priceDate");      // the date text next to the price
  const priceInput = form.elements["price"];
  const gradeSelect = form.elements["grade"];
  const conditionSelect = form.elements["condition"];
  const JUSTTCG_URL = 'api/just_tcg/index.php';
  const TRADE_PRICE_URL = `${JUSTTCG_URL}?route=trade_price`;

  let editing = false;
  let scanner = null;
  let pendingPriceDate = null;   // set by Update Price, sent to the server on Submit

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

  // Today's date as YYYY-MM-DD in the browser's local time
  // (toISOString() uses UTC, which can show tomorrow's date in the evening)
  function todayISO() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }

  // A card with no grade (or "Not graded") is raw
  function isRaw(grade) {
    return grade === "" || grade === "Not graded";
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
    if (updatePriceBtn) updatePriceBtn.classList.add("invisible");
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
    if (updatePriceBtn) updatePriceBtn.classList.remove("invisible");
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

  // Only managers get this button. preventDefault stops it from submitting the form
  // if the button in cards.php doesn't have type="button".
  if (updatePriceBtn) {
    updatePriceBtn.addEventListener("click", (e) => {
      e.preventDefault();
      updatePrice();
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

    // Update Price picked a new date: send it with the price.
    // The server also stamps today's date itself whenever the price changes.
    if (pendingPriceDate) {
      data.price_date = pendingPriceDate;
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

        // Show the date the server actually saved
        if (priceDateEl && result.card && result.card.price_date) {
          priceDateEl.textContent = result.card.price_date;
        }
        pendingPriceDate = null;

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

  // ---- Updating the price on a single card (manager only) ----
  // Fills in the new price and today's date. Nothing is saved until Submit is clicked.
  async function readJson(response) {
    return response.json().catch(() => ({}));
  }
  async function updatePrice() {
    const val = (name) => form.elements[name].value.trim();
    const gradeValue = val("grade");
    const raw = isRaw(gradeValue);

    const values = {
      name:      val("name"),
      set:       val("set"),
      set_num:   val("set_num"),
      printing:  val("printing"),
      lang:      val("language"),
      card_type: raw ? "raw" : "graded",
      condition: raw ? val("condition") : "",
      // "PSA 10" -> "10"; a value with no space (like "10") passes through unchanged
      grade:     raw ? "" : gradeValue.substring(gradeValue.indexOf(" ") + 1).trim()
    };

    if (!values.name || !values.set || !values.set_num) {
      setStatus("Name, set and set number are needed to look up a price.", true);
      return;
    }

    updatePriceBtn.disabled = true;   // stops double-clicks while the lookup runs
    setStatus("Looking up price...");

    try {
      const result = await fetchTcgPrice(values);

      // Graded cards can come back null when there's no listing for that grade
      if (result.price === null || isNaN(result.price)) {
        setStatus("No price found for this card. The current price was left unchanged.", true);
        return;
      }

      priceInput.value = result.price;
      formatPrice();

      pendingPriceDate = todayISO();
      if (priceDateEl) {
        priceDateEl.textContent = pendingPriceDate;
      }

      setStatus(`Price set to $${priceInput.value} (${pendingPriceDate}). Click Submit to save it.`);
    } catch (err) {
      setStatus(err.message, true);
    } finally {
      updatePriceBtn.disabled = false;
    }
  }

  // Graded cards can come back with price null when the default company has no listing for that grade
  async function fetchTcgPrice(values) {
      const body = new FormData();
      Object.entries(values).forEach(([key, value]) => body.append(key, value));

      const result = await readJson(await fetch(TRADE_PRICE_URL, { method: 'POST', body, credentials: 'same-origin' }));
      if (result.success !== true) {
          throw new Error(result.error ?? 'Unable to get a price from JustTCG.');
      }

      return {
          price: result.price === null ? null : Number(result.price),
          priceDate: result.price_date,
          fromApi: true,
          matched: result.matched,
          company: result.grading_company,
      };
  }
}
)();