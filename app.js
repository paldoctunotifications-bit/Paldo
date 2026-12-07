(function () {
  var CAMPUS_NAME = "Cebu Technological University, Daanbantayan Campus";

  function todayPhilippines() {
    var parts = new Intl.DateTimeFormat("en-US", {
      timeZone: "Asia/Manila",
      year: "numeric",
      month: "2-digit",
      day: "2-digit"
    }).formatToParts(new Date());
    var values = {};
    for (var i = 0; i < parts.length; i++) {
      values[parts[i].type] = parts[i].value;
    }
    return values.year + "-" + values.month + "-" + values.day;
  }

  function philippinesMinutesNow() {
    var parts = new Intl.DateTimeFormat("en-US", {
      timeZone: "Asia/Manila",
      hour: "2-digit",
      minute: "2-digit",
      hourCycle: "h23"
    }).formatToParts(new Date());
    var values = {};
    for (var i = 0; i < parts.length; i++) {
      values[parts[i].type] = parts[i].value;
    }
    return Number(values.hour) * 60 + Number(values.minute);
  }

  function hubTimeMinutes(value) {
    var match = /^(\d{1,2}):([0-5]\d)\s*(AM|PM)$/i.exec(String(value || "").trim());
    if (!match) return null;
    var hour = Number(match[1]);
    if (hour < 1 || hour > 12) return null;
    return ((hour % 12) + (match[3].toUpperCase() === "PM" ? 12 : 0)) * 60 + Number(match[2]);
  }

  function rentalOrderGate() {
    var openLabel = state.settings.hubOpenTime || "08:00 AM";
    var closeLabel = state.settings.hubCloseTime || "05:00 PM";
    var openMinutes = hubTimeMinutes(openLabel);
    var closeMinutes = hubTimeMinutes(closeLabel);
    if (openMinutes === null || closeMinutes === null || closeMinutes <= openMinutes) {
      return {
        open: false,
        message: "Rental ordering is unavailable because the campus hub hours are not configured correctly."
      };
    }
    var nowMinutes = philippinesMinutesNow();
    if (nowMinutes < openMinutes || nowMinutes >= closeMinutes) {
      return {
        open: false,
        message: "Rental ordering is closed. Orders are accepted from " + openLabel +
          " to " + closeLabel + " Philippine Time. Please try again during hub hours."
      };
    }
    return { open: true, message: "" };
  }

  function rentOrderBlock(startDate) {
    var today = todayPhilippines();
    if (startDate && startDate < today) {
      return {
        title: "Rental date has passed",
        message: "Choose today (" + today + ") or a future date (tomorrow or later) using Philippine Time."
      };
    }
    var gate = rentalOrderGate();
    return gate.open ? null : { title: "Hub is closed", message: gate.message };
  }

  var state = {
    loggedIn: false,
    adminMode: false,
    currentPage: "landing",
    currentAdminView: "admin-dashboard",
    currentReportTab: "rental",
    user: {
      id: "",
      name: "",
      studentId: "",
      email: "",
      phone: "",
      college: CAMPUS_NAME,
      program: "Bachelor of Science in Information Technology"
    },
    inventory: [],
    myLoans: [],
    history: [],
    rentalEligibility: { eligible: true, reasons: [] },

    settings: {
      overdueRate: 20,
      maxDuration: 14,
      depositPercent: 30,
      hubOpenTime: "08:00 AM",
      hubCloseTime: "05:00 PM"
    },
    adminData: {
      stationery: [],
      rentalRequests: [],
      customers: [],
      payments: [],
      overdue: [],
      damage: [],
      users: [],
      tickets: [],
      listings: [],
      rentalProviderApplications: [],
      campusVerifications: [],
      campusVerificationOwner: false
    },
    helpTickets: [],
    usedListings: [],
    rentalProviderApplication: null,
    catalogSortDescending: { catalogGrid: false, browseGrid: false },
    availabilityCheckId: 0
  };

  function $(id) { return document.getElementById(id); }
  function $$(sel, root) { return (root || document).querySelectorAll(sel); }

  function applyTheme(theme) {
    var isDark = theme === "dark";
    document.body.setAttribute("data-theme", isDark ? "dark" : "light");
    var toggles = $$("[data-theme-toggle]");
    for (var i = 0; i < toggles.length; i++) {
      toggles[i].setAttribute("aria-pressed", String(isDark));
      toggles[i].setAttribute("aria-label", isDark ? "Switch to light mode" : "Switch to dark mode");
      var label = toggles[i].querySelector("[data-theme-label]");
      if (label) label.textContent = isDark ? "Dark mode" : "Light mode";
    }
  }

  function hidePageLoader() {
    var loader = $("pageLoader");
    if (loader) loader.classList.add("hidden");
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (character) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[character];
    });
  }

  function renderRentalEligibilityWarning() {
    var eligibility = state.rentalEligibility || { eligible: true, reasons: [] };
    var message = eligibility.eligible
      ? ""
      : "⚠ RENTAL HOLD: " + (eligibility.reasons || []).join(" ");
    var banners = $$("[data-rental-eligibility-banner]");
    for (var i = 0; i < banners.length; i++) {
      banners[i].textContent = message;
      banners[i].classList.toggle("hidden", eligibility.eligible);
    }
  }

  function apiRequest(action, options) {
    var requestOptions = options || {};
    var actionParts = action.split("&");
    var url = "api.php?action=" + encodeURIComponent(actionParts.shift());
    for (var i = 0; i < actionParts.length; i++) {
      var parameter = actionParts[i].split("=");
      url += "&" + encodeURIComponent(parameter[0]) + "=" + encodeURIComponent(parameter.slice(1).join("="));
    }
    requestOptions.credentials = "same-origin";
    requestOptions.headers = requestOptions.headers || {};
    if (requestOptions.body && typeof requestOptions.body !== "string") {
      requestOptions.headers["Content-Type"] = "application/json";
      requestOptions.body = JSON.stringify(requestOptions.body);
    }
    return fetch(url, requestOptions).then(function (response) {
      return response.json().catch(function () {
        throw new Error("The server returned an invalid response.");
      }).then(function (data) {
        if (!response.ok) throw new Error(data.error || "The request could not be completed.");
        return data;
      });
    });
  }

  function readFileAsDataUrl(file) {
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onload = function () {
        if (typeof reader.result !== "string") {
          reject(new Error("The student ID image could not be read."));
          return;
        }
        resolve(reader.result);
      };
      reader.onerror = function () {
        reject(new Error("The student ID image could not be read."));
      };
      reader.readAsDataURL(file);
    });
  }

  function applyUser(user) {
    if (!state.user) state.user = {};
    state.user.id = user.id || "";
    state.user.name = user.name || "";
    state.user.studentId = user.student_id || "";
    state.user.email = user.email || "";
    state.user.phone = user.phone || "";
    state.user.college = CAMPUS_NAME;
    state.user.program = user.program || "Bachelor of Science in Information Technology";
    state.user.isOwner = Boolean(user.isOwner);
    state.user.linkedUserId = user.linkedUserId ? Number(user.linkedUserId) : 0;
  }

  function loadInventory() {
    var requestedAsAdmin = Boolean(state.adminMode);
    return apiRequest(requestedAsAdmin ? "inventory?scope=admin" : "inventory").then(function (data) {
      if (Boolean(state.adminMode) !== requestedAsAdmin) return;
      state.inventory = data.items || [];
      var availableCount = 0;
      for (var i = 0; i < state.inventory.length; i++) {
        availableCount += state.inventory[i].total - state.inventory[i].rented;
      }
      if ($("homeAvailableUnits")) $("homeAvailableUnits").textContent = availableCount;
      if ($("catalogAvailability")) $("catalogAvailability").textContent = availableCount + " Units Available";
      renderHomeFeatured("all");
      if (state.currentPage === "catalog") renderCatalog("catalogGrid", "all", "");
      if (state.currentPage === "browse") renderCatalog("browseGrid", "all", "");
      if (state.currentPage === "dashboard") renderCatalog("dashRentalGrid", "all", "");
      if (state.adminMode) populateAdminTables();
      if ($("adminAvailableItems")) $("adminAvailableItems").textContent = availableCount;
    });
  }

  function loadSettings() {
    return apiRequest("settings").then(function (data) {
      state.settings = data.settings;
      var durationInput = $("rentDays");
      if (durationInput) durationInput.max = String(state.settings.maxDuration);
      if ($("settingsForm")) {
        $("sOverdue").value = state.settings.overdueRate;
        $("sMaxDays").value = state.settings.maxDuration;
        $("sDepPct").value = state.settings.depositPercent;
        if ($("sHubOpen") && state.settings.hubOpenTime) $("sHubOpen").value = state.settings.hubOpenTime;
        if ($("sHubClose") && state.settings.hubCloseTime) $("sHubClose").value = state.settings.hubCloseTime;
      }
      if ($("rentReturnTime") && state.settings.hubCloseTime) {
        $("rentReturnTime").value = "Before " + state.settings.hubCloseTime + " (Hub Closing)";
      }
      if (state.currentPage === "catalog") renderCatalog("catalogGrid", "all", "");
      if (state.currentPage === "browse") renderCatalog("browseGrid", "all", "");
      if (state.currentPage === "dashboard") renderCatalog("dashRentalGrid", "all", "");
      renderHomeFeatured("all");
    });
  }

  function loadAdminUsers() {
    if (!state.adminMode) return Promise.resolve();
    var userBody = $("admUsersBody");
    var refreshButton = $("btnRefreshUsers");
    var previousBody = userBody ? userBody.innerHTML : "";
    var previousButtonText = refreshButton ? refreshButton.innerHTML : "";
    if (userBody) {
      userBody.setAttribute("aria-busy", "true");
      userBody.innerHTML = "<tr><td colspan='6' class='account-loading'><span class='loading-spinner' aria-hidden='true'></span> Loading accounts...</td></tr>";
    }
    if (refreshButton) {
      refreshButton.disabled = true;
      refreshButton.innerHTML = "<span class='loading-spinner' aria-hidden='true'></span> Loading...";
    }
    return Promise.all([
      apiRequest("users"),
      apiRequest("admin-users"),
      apiRequest("campus-verifications")
    ]).then(function (results) {
      state.adminData.customers = results[0].users || [];
      state.adminData.users = results[1].users || [];
      state.adminData.campusVerifications = results[2].verifications || [];
      state.adminData.campusVerificationOwner = results[2].isOwner === true;
      populateAdminTables();
    }).catch(function (error) {
      if (userBody) userBody.innerHTML = previousBody;
      throw error;
    }).then(function (result) {
      if (userBody) userBody.removeAttribute("aria-busy");
      if (refreshButton) {
        refreshButton.disabled = false;
        refreshButton.innerHTML = previousButtonText;
      }
      return result;
    }, function (error) {
      if (userBody) userBody.removeAttribute("aria-busy");
      if (refreshButton) {
        refreshButton.disabled = false;
        refreshButton.innerHTML = previousButtonText;
      }
      throw error;
    });
  }

  function renderReport(tabName) {
    var reportContent = $("reportContent");
    if (!reportContent) return;
    state.currentReportTab = tabName;
    var rows = "";
    var heading = "";
    var summary = "";
    var headers = [];

    if (tabName === "rental") {
      heading = "Rental Volume Report";
      summary = state.myLoans.length + " rental records · " +
        state.myLoans.filter(function (rental) { return rental.status === "active"; }).length + " currently active";
      headers = ["Loan ID", "Student", "Item", "Start date", "Due date", "Status"];
      for (var i = 0; i < state.myLoans.length; i++) {
        var rental = state.myLoans[i];
        rows += "<tr><td>LN-" + escapeHtml(rental.id) + "</td><td>" +
          escapeHtml(rental.student || state.user.name) + "</td><td>" +
          escapeHtml(rental.itemName) + "</td><td>" + escapeHtml(rental.startDate) +
          "</td><td>" + escapeHtml(rental.dueDate) + "</td><td>" +
          escapeHtml(rental.status) + "</td></tr>";
      }
    } else if (tabName === "financial") {
      heading = "Estimated Rental Fees";
      var expectedTotal = 0;
      headers = ["Loan ID", "Student", "Item", "Days", "Rate/day", "Estimated fee"];
      for (var j = 0; j < state.myLoans.length; j++) {
        var feeRental = state.myLoans[j];
        var days = Math.max(1, Math.ceil((new Date(feeRental.dueDate) - new Date(feeRental.startDate)) / 86400000));
        var fee = days * Number(feeRental.dailyRate);
        expectedTotal += fee;
        rows += "<tr><td>LN-" + escapeHtml(feeRental.id) + "</td><td>" +
          escapeHtml(feeRental.student || state.user.name) + "</td><td>" +
          escapeHtml(feeRental.itemName) + "</td><td>" + days + "</td><td>₱" +
          Number(feeRental.dailyRate).toFixed(2) + "</td><td>₱" + fee.toFixed(2) + "</td></tr>";
      }
      summary = "₱" + expectedTotal.toFixed(2) +
        " estimated from rental rates and durations. This is not a record of payments received.";
    } else if (tabName === "inventory") {
      heading = "Inventory Report";
      headers = ["Item", "Category", "Total units", "Available", "Rented"];
      var totalUnits = 0;
      var availableUnits = 0;
      for (var k = 0; k < state.inventory.length; k++) {
        var item = state.inventory[k];
        var available = Number(item.total) - Number(item.rented);
        totalUnits += Number(item.total);
        availableUnits += available;
        rows += "<tr><td>" + escapeHtml(item.name) + "</td><td>" +
          escapeHtml(item.catLabel) + "</td><td>" + Number(item.total) +
          "</td><td>" + available + "</td><td>" + Number(item.rented) + "</td></tr>";
      }
      summary = totalUnits + " active inventory units · " + availableUnits + " available";
    } else if (tabName === "overdue") {
      heading = "Overdue Rentals";
      var today = todayPhilippines();
      var overdueRentals = state.myLoans.filter(function (rental) {
        return rental.status === "active" && rental.dueDate < today;
      });
      headers = ["Loan ID", "Student", "Item", "Due date", "Days late", "Estimated penalty"];
      for (var n = 0; n < overdueRentals.length; n++) {
        var overdueRental = overdueRentals[n];
        var daysLate = Math.floor((new Date(today) - new Date(overdueRental.dueDate)) / 86400000);
        rows += "<tr><td>LN-" + escapeHtml(overdueRental.id) + "</td><td>" +
          escapeHtml(overdueRental.student || state.user.name) + "</td><td>" +
          escapeHtml(overdueRental.itemName) + "</td><td>" + escapeHtml(overdueRental.dueDate) +
          "</td><td>" + daysLate + "</td><td>₱" +
          (daysLate * Number(state.settings.overdueRate)).toFixed(2) + "</td></tr>";
      }
      summary = overdueRentals.length + " active rentals past their due date. Estimated penalties are not automatically charged.";
    } else {
      return;
    }

    var tableRows = rows || '<tr><td colspan="' + headers.length + '" class="empty-state">No records for this report.</td></tr>';
    reportContent.innerHTML =
      '<div class="report-result"><h3>' + heading + '</h3><p class="report-summary">' +
      escapeHtml(summary) + '</p><div class="table-card"><table class="data-table"><thead><tr>' +
      headers.map(function (header) { return "<th>" + header + "</th>"; }).join("") +
      '</tr></thead><tbody>' + tableRows + '</tbody></table></div></div>';
  }

  function loadDamageReports() {
    if (!state.adminMode) return Promise.resolve();
    return apiRequest("damage-reports").then(function (data) {
      var reports = (data.reports || []).map(function (report) {
        var cost = report.assessedCost !== null
          ? "Assessed ₱" + Number(report.assessedCost).toFixed(2)
          : report.estimatedCost === null
            ? "Not estimated"
            : "Estimate ₱" + Number(report.estimatedCost).toFixed(2);
        var refundRemaining = Number(report.refundRemaining || 0);
        var fineRemaining = Number(report.fineRemaining || 0);
        return {
          id: report.id,
          rentalId: report.rentalId,
          rentalStatus: report.rentalStatus,
          incId: "DMG-" + report.id,
          student: report.student + " (" + report.studentId + ")",
          item: report.item,
          desc: report.type === "lost" ? "Lost: " + report.description : "Damaged: " + report.description,
          cost: cost,
          status: report.status === "reported"
            ? "Needs staff assessment"
            : report.status === "under_review"
              ? !report.allDamageAssessed
                ? "Other reports need assessment"
                : report.canMarkDone
                  ? "Ready to mark Done"
                  : "Fine settlement pending — ₱" + fineRemaining.toFixed(2) +
                    (refundRemaining > 0.009
                      ? " · refund ₱" + refundRemaining.toFixed(2) + " pending (does not block Done)"
                      : "")
              : "Done — assessment/fines settled" +
                (refundRemaining > 0.009 ? " · refund ₱" + refundRemaining.toFixed(2) + " pending" : ""),
          isResolved: report.status === "resolved",
          hasAssessment: report.assessedCost !== null,
          allDamageAssessed: report.allDamageAssessed,
          canMarkDone: report.canMarkDone,
          refundRemaining: refundRemaining,
          fineRemaining: fineRemaining,
          date: report.date,
          assessmentNotes: report.assessmentNotes || ""
        };
      });
      state.adminData.damage = reports;
      populateAdminTables();
    });
  }

  function loadAdminOperations() {
    if (!state.adminMode) return Promise.resolve();
    return Promise.all([
      apiRequest("payments"),
      apiRequest("overdue"),
      apiRequest("support"),
      apiRequest("used-listings"),
      apiRequest("rental-provider-applications")
    ]).then(function (results) {
      state.adminData.payments = results[0].payments || [];
      state.adminData.overdue = results[1].overdue || [];
      state.adminData.tickets = results[2].tickets || [];
      state.adminData.listings = results[3].listings || [];
      state.adminData.rentalProviderApplications = results[4].applications || [];
      populateAdminTables();
    });
  }

  function renderChatBubbles(container, messages, viewerRole, resetToTop) {
    if (!container) return;
    if (viewerRole === "student") {
      state.studentChatMessages = messages || [];
    }
    if (!messages || !messages.length) {
      if (viewerRole === "student") {
        container.innerHTML =
          '<div class="chat-bubble other">' +
            '<div>Hi, I\'m the <strong>₱aldo Virtual Agent</strong>.<br><br>By using chat, you agree to ₱aldo recording and using it for support and rental assistance.<br><br>How can I help today?</div>' +
            '<span class="chat-meta">₱aldo Virtual Agent</span>' +
          '</div>';
      } else {
        container.innerHTML = '<p class="empty-state">No messages in this conversation yet.</p>';
      }
      return;
    }
    var wasAtBottom = container.scrollHeight - container.scrollTop - container.clientHeight < 40;
    container.innerHTML = messages.map(function (m) {
      var isMe = m.senderRole === viewerRole;
      return '<div class="chat-bubble ' + (isMe ? "me" : "other") + '">' +
        '<div>' + escapeHtml(m.message) + '</div>' +
        '<span class="chat-meta">' + escapeHtml(m.senderName) + ' · ' + escapeHtml(m.createdAt || "") + '</span>' +
      '</div>';
    }).join("");
    if (resetToTop) {
      container.scrollTop = 0;
    } else if (wasAtBottom || container.scrollTop === 0) {
      container.scrollTop = container.scrollHeight;
    }
  }

  function loadStudentChat() {
    if (!state.loggedIn || state.adminMode) return Promise.resolve();
    return apiRequest("chat-messages&as=student").then(function (data) {
      renderChatBubbles($("studentChatMessages"), data.messages || [], "student", Boolean(data.timedOut));
      if (data.timedOut) {
        showToast("No active agent replied within 30 minutes. Conversation reset.", "info");
      }
    });
  }

  function loadAdminChat(userId) {
    if (!state.adminMode) return Promise.resolve();
    var targetId = userId || state.adminChatUserId || "";
    var query = targetId ? "chat-messages&userId=" + encodeURIComponent(targetId) : "chat-messages";
    return apiRequest(query).then(function (data) {
      var threads = data.threads || [];
      state.adminChatUserId = data.activeUserId || (threads[0] ? threads[0].userId : null);
      var threadsEl = $("adminChatThreads");
      if (threadsEl) {
        threadsEl.innerHTML = threads.length
          ? threads.map(function (th) {
            var active = String(th.userId) === String(state.adminChatUserId);
            return '<button type="button" class="chat-thread-item' + (active ? " active" : "") + '" data-chat-user="' + escapeHtml(th.userId) + '">' +
              '<strong>' + escapeHtml(th.studentName) + ' <small style="display:inline;">(' + escapeHtml(th.studentId) + ')</small></strong>' +
              '<small>' + (th.lastSender === "admin" ? "You: " : "") + escapeHtml(th.lastMessage) + '</small>' +
            '</button>';
          }).join("")
          : '<p class="empty-state">No student chats yet.</p>';
      }
      renderChatBubbles($("adminChatMessages"), data.messages || [], "admin");
    });
  }

  function loadAdminChatFeedback() {
    if (!state.adminMode) return Promise.resolve();
    return apiRequest("chat-feedback").then(function (data) {
      var wrap = $("adminChatFeedback");
      if (!wrap) return;
      var rows = data.feedback || [];
      var emojiMap = { 1: "😡 Very dissatisfied", 2: "🙁 Dissatisfied", 3: "😐 Neutral", 4: "🙂 Satisfied", 5: "😄 Very Satisfied" };
      wrap.innerHTML = rows.length
        ? rows.map(function (fb) {
          return '<article class="admin-card">' +
            '<strong>' + escapeHtml(fb.studentName) + ' (' + escapeHtml(fb.studentId) + ')</strong> ' +
            '<span class="tag tag-neutral">' + escapeHtml(emojiMap[fb.rating] || (fb.rating + "/5")) + '</span>' +
            '<p style="margin:6px 0 4px;">' +
              (fb.resolved ? '<strong>Resolved:</strong> ' + escapeHtml(fb.resolved) + ' · ' : '') +
              (fb.ease ? '<strong>Ease:</strong> ' + escapeHtml(fb.ease) + '/5' : '') +
            '</p>' +
            (fb.remarks ? '<p style="margin:4px 0;"><strong>Remarks:</strong> ' + escapeHtml(fb.remarks) + '</p>' : '') +
            '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;">' +
              '<small>' + escapeHtml(fb.createdAt) + '</small>' +
              '<button type="button" class="btn btn-danger btn-xs" data-delete-feedback="' + escapeHtml(fb.id) + '">Remove</button>' +
            '</div>' +
          '</article>';
        }).join("")
        : '<p class="empty-state">No chat feedback submitted yet.</p>';
    });
  }

  function loadHelpCenter() {
    if (!state.loggedIn || state.adminMode) return Promise.resolve();
    return Promise.all([
      apiRequest("support"),
      apiRequest("used-listings"),
      apiRequest("rental-provider-applications"),
      loadStudentChat()
    ]).then(function (results) {
      state.helpTickets = results[0].tickets || [];
      state.usedListings = results[1].listings || [];
      state.rentalProviderApplication = results[2].application || null;
      renderHelpCenter();
      updateListingTypeFields();
    });
  }

  function updateListingTypeFields() {
    if (!$("usedListingType")) return;
    var rentListing = $("usedListingType").value === "rent";
    var providerApproved = state.rentalProviderApplication &&
      state.rentalProviderApplication.status === "approved";
    var showSaleFields = !rentListing;
    if ($("itemBasicFields")) $("itemBasicFields").classList.toggle("hidden", !showSaleFields);
    $("usedItemTitle").required = showSaleFields;
    $("usedItemDescription").required = showSaleFields;
    $("rentalListingFields").classList.toggle("hidden", !rentListing);
    $("saleListingFields").classList.toggle("hidden", rentListing);
    $("rentalProviderApplicationPanel").classList.toggle("hidden", !rentListing || providerApproved);
    if ($("rentalProviderListingFields")) $("rentalProviderListingFields").classList.add("hidden");
    $("usedItemPrice").required = !rentListing;
    $("usedItemContactConsent").required = !rentListing;
    $("usedItemContactPhone").required = !rentListing;
    $("usedItemMeetupLocation").required = !rentListing;
    if ($("usedItemMeetupDate")) {
      var phToday = todayPhilippines();
      $("usedItemMeetupDate").min = phToday;
      if (!$("usedItemMeetupDate").value || $("usedItemMeetupDate").value < phToday) {
        $("usedItemMeetupDate").value = phToday;
      }
    }
    $("usedItemCondition").required = !rentListing;
    if ($("usedItemContactPhone") && !$("usedItemContactPhone").value &&
        state.user && state.user.phone) {
      $("usedItemContactPhone").value = state.user.phone;
    }
    $("usedItemRate").required = false;
    $("usedItemDeposit").required = false;
    $("usedItemStock").required = false;
    $("usedItemRentalCondition").required = false;
    var providerApplicationNeeded = rentListing && !providerApproved &&
      (!state.rentalProviderApplication || state.rentalProviderApplication.status === "rejected");
    if ($("providerFullName")) {
      $("providerFullName").required = providerApplicationNeeded;
      if (!$("providerFullName").value && state.user && state.user.name) $("providerFullName").value = state.user.name;
    }
    if ($("providerStudentId")) {
      $("providerStudentId").required = providerApplicationNeeded;
      if (!$("providerStudentId").value && state.user && state.user.studentId) $("providerStudentId").value = state.user.studentId;
    }
    $("providerYearLevel").required = providerApplicationNeeded;
    if ($("providerSection")) $("providerSection").required = providerApplicationNeeded;
    $("providerStudentIdPhoto").required = providerApplicationNeeded;
    $("providerEnrollmentConfirmed").required = providerApplicationNeeded;
    $("providerEmailConfirmed").required = providerApplicationNeeded;
    $("providerTermsAccepted").required = providerApplicationNeeded;
    $("providerRentalPolicyAccepted").required = providerApplicationNeeded;
    $("providerDepositPolicyAccepted").required = providerApplicationNeeded;
    var applyButton = $("btnRentalProviderApply");
    if (applyButton) {
      applyButton.disabled = !!(state.rentalProviderApplication &&
        state.rentalProviderApplication.status === "pending");
      applyButton.textContent = applyButton.disabled
        ? "Application Awaiting Review" : "Submit Rental Provider Application";
    }
    var listingButton = $("btnSubmitItemListing");
    if (listingButton) {
      listingButton.classList.toggle("hidden", rentListing);
    }
  }

  function loadRentals() {
    if (!state.loggedIn) {
      state.myLoans = [];
      state.history = [];
      state.rentalEligibility = { eligible: true, reasons: [] };
      renderRentalEligibilityWarning();
      return Promise.resolve();
    }
    return apiRequest("rentals").then(function (data) {
      state.myLoans = data.rentals || [];
      state.history = state.myLoans.filter(function (rental) { return rental.status === "returned"; });
      state.rentalEligibility = data.rentalEligibility || { eligible: true, reasons: [] };
      renderRentalEligibilityWarning();
      if (state.currentPage === "dashboard") renderDashboard();
      if (state.currentPage === "my-rentals") renderMyRentals();
      if (state.currentPage === "history") renderHistory();
      if (state.adminMode) {
        updateAdminMetrics();
        populateAdminTables();
        updateReturnOptions();
      }
    });
  }

  function showRequestError(error) {
    showToast(error.message || "The request could not be completed.", "error");
  }

  function showToast(msg, type) {
    var box = $("toastBox");
    var t = document.createElement("div");
    t.className = "toast " + (type || "info");
    t.textContent = msg;
    box.appendChild(t);
    setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 4200);
  }

  function showModal(id) { $(id).classList.remove("hidden"); }
  function hideModal(id) { $(id).classList.add("hidden"); }

  function navigatePage(page) {
    state.currentPage = page;
    var sections = $$(".page-section");
    for (var i = 0; i < sections.length; i++) { sections[i].classList.remove("active"); }

    var target = null;
    if (!state.loggedIn) {
      if (page === "landing" || page === "catalog" || page === "about") {
        target = $("page-" + page);
      } else {
        showModal("loginModal");
        return;
      }
    } else {
      if (page === "landing") target = $("page-landing");
      else if (page === "catalog") target = $("page-catalog");
      else if (page === "about") target = $("page-about");
      else if (page === "dashboard") target = $("page-user-dashboard");
      else if (page === "browse") target = $("page-user-browse");
      else if (page === "my-rentals") target = $("page-user-my-rentals");
      else if (page === "history") target = $("page-user-history");
      else if (page === "help") target = $("page-user-help");
    }

    if (target) target.classList.add("active");

    var pubLinks = $$("[data-page]");
    for (var j = 0; j < pubLinks.length; j++) {
      pubLinks[j].classList.toggle("active", pubLinks[j].getAttribute("data-page") === page);
    }
    var uLinks = $$("[data-upage]");
    for (var k = 0; k < uLinks.length; k++) {
      uLinks[k].classList.toggle("active", uLinks[k].getAttribute("data-upage") === page);
    }
    var nlClose = $("navLinks");
    var unlClose = $("userNavLinks");
    if (nlClose) nlClose.classList.remove("open");
    if (unlClose) unlClose.classList.remove("open");

    window.scrollTo({ top: 0, behavior: "smooth" });

    if (page === "catalog") renderCatalog("catalogGrid", "all", "");
    if (page === "browse") renderCatalog("browseGrid", "all", "");
    if (page === "dashboard") {
      renderDashboard();
      renderCatalog("dashRentalGrid", "all", "");
      loadRentals().catch(showRequestError);
    }
    if (page === "my-rentals") {
      renderMyRentals();
      loadRentals().catch(showRequestError);
    }
    if (page === "history") renderHistory();
    if (page === "help") loadHelpCenter().catch(showRequestError);
  }

  function loginUser(user) {
    applyUser(user);
    state.loggedIn = true;
    $("pubNavbar").classList.add("hidden");
    $("userTopbar").classList.remove("hidden");
    if ($("mobileBottomNav")) $("mobileBottomNav").classList.remove("hidden");
    $("siteFooter").classList.add("hidden");
    $("userNameSm").textContent = state.user.name;
    $("userAvatarSm").textContent = state.user.name.split(" ").map(function (w) { return w[0]; }).join("");
    navigatePage("dashboard");
    showToast("Welcome, " + state.user.name + "!", "success");
    fetchNotificationCount();
  }

  function openProfileModal() {
    var menu = $("userProfileMenu");
    if (menu) menu.classList.add("hidden");
    if ($("userPill")) $("userPill").setAttribute("aria-expanded", "false");
    $("profileName").value = state.user.name || "";
    $("profileStudentId").value = state.user.studentId || "";
    $("profileEmail").value = state.user.email || "";
    $("profilePhone").value = state.user.phone || "";
    $("profileSchool").value = state.user.college || "";
    $("profileProgram").value = state.user.program || "";
    $("profilePassword").value = "";
    $("profileDisplayName").textContent = state.user.name || "Student";
    var initials = (state.user.name || "Student").split(" ").filter(Boolean).map(function (word) {
      return word[0];
    }).join("").slice(0, 2).toUpperCase();
    $("profileAvatar").textContent = initials;
    showModal("profileModal");
  }

  function logoutUser() {
    apiRequest("logout", { method: "POST" }).then(function () {
      state.loggedIn = false;
      state.adminMode = false;
      state.myLoans = [];
      state.history = [];
      $("pubNavbar").classList.remove("hidden");
      $("userTopbar").classList.add("hidden");
      if ($("mobileBottomNav")) $("mobileBottomNav").classList.add("hidden");
      $("adminShell").classList.add("hidden");
      $("mainContent").style.display = "";
      $("siteFooter").classList.remove("hidden");
      navigatePage("landing");
      renderHomeFeatured("all");
      showToast("You have been logged out.", "info");
    }).catch(showRequestError);
  }

  function enterAdmin() {
    state.adminMode = true;
    $("pubNavbar").classList.add("hidden");
    $("userTopbar").classList.add("hidden");
    if ($("mobileBottomNav")) $("mobileBottomNav").classList.add("hidden");
    $("mainContent").style.display = "none";
    $("siteFooter").classList.add("hidden");
    $("adminShell").classList.remove("hidden");
    var isOwner = Boolean(state.user && state.user.isOwner);
    var helpNav = document.querySelector('[data-av="admin-help"]');
    if (helpNav) helpNav.classList.toggle("hidden", !isOwner);
    var settingsNav = document.querySelector('[data-av="admin-settings"]');
    if (settingsNav) settingsNav.classList.toggle("hidden", !isOwner);
    navigateAdmin("admin-dashboard");
    return Promise.all([loadInventory(), loadRentals(), loadAdminUsers(), loadDamageReports(), loadAdminOperations(), loadSettings()]).then(function () {
      updateAdminMetrics();
      populateAdminTables();
      updateReturnOptions();
      showToast("Administrator dashboard opened.", "success");
    }).catch(showRequestError);
  }

  function exitAdmin() {
    state.adminMode = false;
    state.loggedIn = false;
    state.user = null;
    $("adminShell").classList.add("hidden");
    $("mainContent").style.display = "";
    apiRequest("admin-logout", { method: "POST" }).catch(function () {});
    $("pubNavbar").classList.remove("hidden");
    $("userTopbar").classList.add("hidden");
    if ($("mobileBottomNav")) $("mobileBottomNav").classList.add("hidden");
    $("siteFooter").classList.remove("hidden");
    navigatePage("landing");
    loadInventory().catch(function () {});
    renderHomeFeatured("all");
    showToast("Exited administrator session.", "info");
  }

  function navigateAdmin(view) {
    if (view === "admin-help" && (!state.user || !state.user.isOwner)) {
      showToast("Only the system owner can access Help & Marketplace.", "error");
      view = "admin-dashboard";
    }
    if (view === "admin-settings" && (!state.user || !state.user.isOwner)) {
      showToast("Only the system owner can access System Settings.", "error");
      view = "admin-dashboard";
    }
    state.currentAdminView = view;
    var views = $$(".admin-view");
    for (var i = 0; i < views.length; i++) { views[i].classList.remove("active"); }
    var target = $("av-" + view);
    if (target) target.classList.add("active");

    var items = $$(".as-item");
    for (var j = 0; j < items.length; j++) {
      items[j].classList.toggle("active", items[j].getAttribute("data-av") === view);
    }
    var sbClose = $("adminSidebar");
    var bdClose = $("adminSidebarBackdrop");
    if (sbClose) sbClose.classList.remove("open");
    if (bdClose) bdClose.classList.add("hidden");
    if (view === "admin-rentals" || view === "admin-dashboard") {
      loadRentals().catch(showRequestError);
    }
    if (view === "admin-inventory") {
      loadInventory().catch(showRequestError);
    }
    if (view === "admin-help") {
      loadAdminChat(state.adminChatUserId).catch(showRequestError);
      loadAdminChatFeedback().catch(showRequestError);
    }
  }

  function buildItemCard(item) {
    var avail = item.total - item.rented;
    var pct = Math.round((avail / item.total) * 100);
    var fillClass = pct > 50 ? "high" : pct > 20 ? "med" : "low";
    var tagClass = avail > 5 ? "tag-success" : avail > 2 ? "tag-warning" : "tag-danger";

    var specsHtml = "";
    for (var i = 0; i < item.specs.length; i++) {
      specsHtml += "<li>" + escapeHtml(item.specs[i]) + "</li>";
    }

    return '<div class="item-card" data-item-id="' + item.id + '">' +
      '<div class="ic-top">' +
        '<span class="tag ' + tagClass + '">' + avail + ' available</span>' +
      '</div>' +
      '<div class="ic-name">' + escapeHtml(item.name) + '</div>' +
      '<div class="ic-desc">' + escapeHtml(item.desc) + '</div>' +
      '<ul class="ic-specs">' + specsHtml + '</ul>' +
      '<div class="ic-stock-bar"><div class="ic-stock-fill ' + fillClass + '" style="width:' + pct + '%"></div></div>' +
      '<div class="ic-stock-text">' + avail + ' of ' + item.total + ' units available (' + pct + '%)</div>' +
      '<div class="ic-price-row">' +
        '<div class="ic-rate">₱' + Number(item.dailyRate).toFixed(2) + '<small>/day</small></div>' +
        '<div class="ic-deposit">' + String(state.settings.depositPercent).replace(/\.00$/, "") + '% of fee deposit</div>' +
      '</div>' +
      '<button type="button" class="btn-rent" data-rent-id="' + item.id + '">Rent This Item ➔</button>' +
    '</div>';
  }

  function renderCatalog(gridId, category, search) {
    var grid = $(gridId);
    if (!grid) return;
    var html = "";
    var items = state.inventory.slice().sort(function (a, b) {
      var order = a.name.localeCompare(b.name);
      return state.catalogSortDescending[gridId] ? -order : order;
    });
    for (var i = 0; i < items.length; i++) {
      var item = items[i];
      if (category !== "all" && item.category !== category) continue;
      if (search && item.name.toLowerCase().indexOf(search.toLowerCase()) === -1 &&
          item.desc.toLowerCase().indexOf(search.toLowerCase()) === -1 &&
          item.catLabel.toLowerCase().indexOf(search.toLowerCase()) === -1) continue;
      html += buildItemCard(item);
    }
    var emptyMessage = state.inventory.length
      ? "No items match your filter."
      : "No items have been added to the rental inventory yet.";
    grid.innerHTML = html || '<p style="color:var(--text-muted);padding:40px;text-align:center;">' + emptyMessage + '</p>';
  }

  function renderHomeFeatured(category) {
    renderCatalog("homeFeaturedGrid", category, "");
  }

  function renderDashboard() {
    $("dashUserName").textContent = state.user.name.split(" ")[0];
    var activeLoans = state.myLoans.filter(function (loan) { return loan.status === "active"; });
    var pendingLoans = state.myLoans.filter(function (loan) { return loan.status === "pending" || loan.status === "approved"; });
    $("dashActiveCount").textContent = activeLoans.length;
    if ($("dashPendingCount")) {
      $("dashPendingCount").textContent = pendingLoans.length;
    }
    var dueCount = 0;
    var totalDeposit = 0;
    for (var i = 0; i < activeLoans.length; i++) {
      totalDeposit += Number(activeLoans[i].deposit);
      if (activeLoans[i].dueDate === todayPhilippines()) dueCount++;
    }
    $("dashDueCount").textContent = dueCount;
    $("dashDepositHeld").textContent = "₱" + totalDeposit;

    var notice = $("dashPendingNotice");
    if (notice) {
      if (pendingLoans.length > 0) {
        var pendingNames = pendingLoans.map(function (p) {
          return "<strong>" + escapeHtml(p.itemName) + "</strong> (" + (p.status === "approved" ? "Approved, ready for pickup" : "Pending admin review") + ")";
        }).join(", ");
        notice.innerHTML = "<span><strong>Rental Reservation" + (pendingLoans.length > 1 ? "s" : "") + " in progress:</strong> " + pendingNames + "</span>" +
          "<button type='button' class='btn btn-outline btn-xs' data-page='my-rentals'>View in My Rentals ➔</button>";
        notice.classList.remove("hidden");
      } else {
        notice.classList.add("hidden");
      }
    }
  }

  function renderMyRentals() {
    renderRentalEligibilityWarning();
    var body = $("myRentalsBody");
    if (!body) return;
    var today = todayPhilippines();

    var timelineWrap = $("rentalTimelineWrap");
    if (timelineWrap) {
      var timelineRentals = state.myLoans.filter(function(r) {
        return !r.studentConfirmedAt && r.status !== "rejected";
      });
      if (timelineRentals.length === 0) {
        timelineWrap.innerHTML = "";
      } else {
        var tlHtml = '<div class="rental-timeline-section"><h3>📦 Rental Tracking</h3>';
        timelineRentals.forEach(function(ln) {
          var isOverdue = ln.status === "active" && ln.dueDate && ln.dueDate < today;
          var cardClass = isOverdue ? "rental-track-card rt-overdue" : "rental-track-card";

          var steps = [
            { icon: "📝", label: "Requested", sub: ln.startDate || "" },
            { icon: "✅", label: "Approved",  sub: "" },
            { icon: "📦", label: "Active",    sub: ln.pickupTime ? "Pick up: " + ln.pickupTime : "" },
            { icon: "📅", label: "Due",       sub: ln.dueDate || "" },
            { icon: "🏁", label: "Returned",  sub: "" }
          ];

          var stepStates;
          if (ln.status === "pending") {
            stepStates = ["rt-active", "rt-pending", "rt-pending", "rt-pending", "rt-pending"];
          } else if (ln.status === "approved") {
            stepStates = ["rt-done", "rt-active", "rt-pending", "rt-pending", "rt-pending"];
          } else if (ln.status === "active" && isOverdue) {
            stepStates = ["rt-done", "rt-done", "rt-done", "rt-overdue", "rt-pending"];
          } else if (ln.status === "active") {
            stepStates = ["rt-done", "rt-done", "rt-active", "rt-pending", "rt-pending"];
          } else {
            stepStates = ["rt-done", "rt-done", "rt-done", "rt-done", "rt-done"];
          }

          var statusLabel = isOverdue ? "⚠ OVERDUE" : ln.status === "returned"
            ? "Return successful" : ln.status.charAt(0).toUpperCase() + ln.status.slice(1);
          var statusColor = isOverdue ? "#ef4444"
            : ln.status === "returned" || ln.status === "active" ? "#22c55e"
              : ln.status === "approved" ? "#3b82f6" : "#f59e0b";

          tlHtml += '<div class="' + cardClass + '">' +
            '<div class="rental-track-card-title">' +
              '<div><strong>' + escapeHtml(ln.itemName) + '</strong>&nbsp;&nbsp;<small>LN-' + ln.id + '</small></div>' +
              '<span class="tag" style="background:' + statusColor + ';color:#fff;border-color:' + statusColor + ';">' + statusLabel + '</span>' +
            '</div>' +
            '<div class="rt-steps">';

          steps.forEach(function(step, idx) {
            tlHtml += '<div class="rt-step ' + stepStates[idx] + '">' +
              '<div class="rt-dot">' + step.icon + '</div>' +
              '<div class="rt-label">' + step.label + '</div>' +
              (step.sub ? '<div class="rt-sublabel">' + escapeHtml(step.sub) + '</div>' : '') +
            '</div>';
          });

          tlHtml += '</div>';
          if (ln.status === "returned") {
            tlHtml += '<p class="rental-return-confirmation" role="status">✓ Your item return was recorded successfully. Confirm below to acknowledge it.</p>';
          }
          tlHtml += '</div>';
        });
        tlHtml += '</div>';
        timelineWrap.innerHTML = tlHtml;
      }
    }
    var html = "";
    for (var i = 0; i < state.myLoans.length; i++) {
      var ln = state.myLoans[i];
      if (ln.studentConfirmedAt) continue;
      var isOverdue = ln.status === "active" && ln.dueDate && ln.dueDate < today;
      var statusClass = isOverdue ? "tag-danger"
        : ln.status === "active" || ln.status === "approved" || ln.status === "returned" ? "tag-success"
        : ln.status === "pending" ? "tag-warning" : "tag-neutral";
      var statusLabel = isOverdue ? "⚠ OVERDUE" : ln.status === "returned"
        ? "Return successful" : ln.status;
      var statusTag = '<span class="tag ' + statusClass + '">' + escapeHtml(statusLabel) + '</span>';
      var pickupInfo = ln.pickupStation ? '<br><small style="color:var(--text-muted);font-size:0.78rem;">📍 Pickup: ' + escapeHtml(ln.pickupStation) + '</small>' : '';
      if (ln.pickupTime) {
        pickupInfo += '<br><small style="color:var(--text-muted);font-size:0.78rem;">⏰ ' + escapeHtml(ln.pickupTime) + '</small>';
      }
      if (ln.pickedUpAt) {
        pickupInfo += '<br><small style="color:var(--success);font-size:0.75rem;">Dispatched: ' + escapeHtml(String(ln.pickedUpAt).slice(11, 16)) + '</small>';
      }
      var returnInfo = '<br><small style="color:var(--text-muted);font-size:0.78rem;">⌛ By ' + escapeHtml(ln.returnTime || "05:00 PM") + '</small>';
      if (ln.returnStation) {
        returnInfo += '<br><small style="color:var(--text-muted);font-size:0.78rem;">📍 Return: ' + escapeHtml(ln.returnStation) + '</small>';
      }
      html += "<tr>" +
        "<td>" + escapeHtml(ln.itemName) + "</td>" +
        "<td><strong>LN-" + ln.id + "</strong></td>" +
        "<td>" + escapeHtml(ln.startDate) + pickupInfo + "</td>" +
        "<td>" + escapeHtml(ln.dueDate) + returnInfo + "</td>" +
        "<td>₱" + ln.dailyRate + "/day</td>" +
        "<td>₱" + ln.deposit + "</td>" +
        "<td>" + statusTag + "</td>" +
        "<td>" + (ln.status === "active"
          ? "<button type='button' class='btn btn-outline btn-xs' data-report-rental='" + escapeHtml(ln.id) + "'>Report issue</button>"
          : (ln.status === "rejected" || ln.status === "returned")
            ? "<button type='button' class='btn btn-primary btn-xs' data-confirm-rental='" + escapeHtml(ln.id) + "'>" +
              (ln.status === "returned" ? "Confirm return" : "Dismiss") + "</button>"
            : "—") + "</td>" +
      "</tr>";
    }
    body.innerHTML = html || '<tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:40px;">No current rental requests.</td></tr>';
  }

  function renderHistory() {
    var body = $("historyBody");
    if (!body) return;
    var html = "";
    for (var i = 0; i < state.history.length; i++) {
      var h = state.history[i];
      html += "<tr>" +
        "<td>" + escapeHtml(h.itemName) + "</td>" +
        "<td>LN-" + h.id + "</td>" +
        "<td>" + escapeHtml(h.startDate) + " – " + escapeHtml(h.dueDate) + "</td>" +
        "<td>₱" + (h.dailyRate * Math.max(1, Math.ceil((new Date(h.dueDate) - new Date(h.startDate)) / 86400000))) + "</td>" +
        "<td>₱" + h.deposit + "</td>" +
        "<td><span class='tag tag-success'>Returned</span><br>" +
          escapeHtml(h.returnDate ? String(h.returnDate).slice(0, 16) : "Date unavailable") +
          (h.returnCondition ? " · " + escapeHtml(h.returnCondition) : "") +
          (h.returnNotes ? "<br>" + escapeHtml(h.returnNotes) : "") + "</td>" +
      "</tr>";
    }
    body.innerHTML = html || '<tr><td colspan="6" style="text-align:center;color:var(--text-muted);padding:40px;">No history yet.</td></tr>';
  }

  function renderHelpCenter() {
    var application = state.rentalProviderApplication;
    var guideWrap = $("providerApprovedGuide");
    if (guideWrap) {
      if (application && application.status === "approved" && application.userRole === "admin") {
        guideWrap.innerHTML =
          '<div class="provider-accepted-box">' +
            '<div class="provider-accepted-badge">✅ Rental Provider Application Approved</div>' +
            '<h4>Welcome to Paldo: Stationery Rental System!</h4>' +
            '<p>You are now officially registered as a Rental Provider, with administrator access to manage your own rental items.</p>' +
            '<div class="provider-admin-guide">' +
              '<strong>Admin Portal Access Instructions:</strong>' +
              '<ol>' +
                '<li>Log out of your student account.</li>' +
                '<li>On the login screen, select the Paldo logo to open the Admin Portal login.</li>' +
                '<li>Log in with the same School ID and password assigned to your account.</li>' +
                '<li>Use the portal to manage your own rental items and requests.</li>' +
              '</ol>' +
              '<strong>IMPORTANT: Account Confidentiality and Security Notice</strong>' +
              '<p>Your credentials and Admin Portal access are confidential. You are the only person authorized to use this account. Never share your password or allow anyone else to use your account.</p>' +
              '<p>Sharing credentials or unauthorized use may result in account suspension and permanent revocation of administrator privileges.</p>' +
            '</div>' +
          '</div>';
      } else if (application && application.status === "approved") {
        guideWrap.innerHTML =
          '<div class="provider-accepted-box"><div class="provider-accepted-badge">✅ Rental Provider Application Approved</div>' +
          '<p>Your application is approved, but administrator access is not active on your account yet. Refresh this page or contact the system owner. Do not use another person’s credentials.</p></div>';
      } else if (application && application.status === "pending") {
        guideWrap.innerHTML =
          '<div class="provider-status-pill pending"><strong>⏳ Rental Provider Application: Pending Review</strong>' +
          '<p>Thanks for applying. Your application is awaiting administrator review. You are not officially approved yet, and Admin Portal access is not available until approval.</p></div>';
      } else if (application && application.status === "rejected" &&
                 application.reviewNote === "Your rental provider account has been revoked.") {
        guideWrap.innerHTML =
          '<div class="provider-status-pill rejected"><strong>🚫 Your rental provider account has been revoked</strong>' +
          '<br><small>Administrator access was removed from your account. Please apply again under <strong>Rent out my item</strong>.</small></div>';
      } else if (application && application.status === "rejected") {
        guideWrap.innerHTML =
          '<div class="provider-status-pill rejected"><strong>❌ Rental Provider Application: Rejected</strong>' +
          (application.reviewNote ? '<br><strong>Reason:</strong> ' + escapeHtml(application.reviewNote) : '') +
          '<br><small>You may update your details under <strong>Rent out my item</strong> and resubmit.</small></div>';
      } else {
        guideWrap.innerHTML = "";
      }
      var myListings = (state.usedListings || []).filter(function (l) { return Number(l.isMine); });
      if (myListings.length) {
        guideWrap.innerHTML += myListings.slice(0, 3).map(function (l) {
          var meetupHint = (l.meetupLocation || l.meetupDate || l.meetupTime)
            ? '<br><small>' +
              (l.meetupLocation ? '📍 Meetup: ' + escapeHtml(l.meetupLocation) : '') +
              (l.meetupDate ? ' · 📅 Date: ' + escapeHtml(l.meetupDate) : '') +
              (l.meetupTime ? ' · ⏰ Time: ' + escapeHtml(l.meetupTime) : '') +
              '</small>'
            : '';
          if (l.status === "approved") {
            return '<div class="provider-accepted-box" style="margin-top:8px;"><strong>✅ Item Listing Approved:</strong> ' +
              escapeHtml(l.title) + (l.adminNote ? ' — ' + escapeHtml(l.adminNote) : '') + meetupHint + '</div>';
          }
          if (l.status === "rejected") {
            return '<div class="provider-status-pill rejected" style="margin-top:8px;"><strong>❌ Item Listing Rejected:</strong> ' +
              escapeHtml(l.title) + (l.adminNote ? ' — ' + escapeHtml(l.adminNote) : '') + '</div>';
          }
          return '<div class="provider-status-pill pending" style="margin-top:8px;"><strong>⏳ Item Listing Pending:</strong> ' +
            escapeHtml(l.title) + meetupHint + '</div>';
        }).join("");
      }
    }

    var providerStatus = $("rentalProviderStatus");
    if (providerStatus) {
      var application = state.rentalProviderApplication;
      providerStatus.innerHTML = application
        ? '<article class="notification-entry"><strong>Rental provider application: ' +
          escapeHtml(application.status) + '</strong>' +
          (application.status === "approved"
            ? application.userRole === "admin"
              ? '<p>You are approved as a rental provider. Admin access is enabled for managing your own rental items; see the access instructions above.</p>'
              : '<p>Your application is approved. Administrator access is not active yet; contact the system owner if it does not appear after refreshing.</p>'
            : application.status === "pending"
              ? '<p>Your application is awaiting administrator review. Portal access is available only after approval.</p>'
              : '<p>Your application was not approved. Review the note below and update your application.</p>') +
          (application.reviewNote ? '<p><strong>Review note:</strong> ' +
            escapeHtml(application.reviewNote) + '</p>' : '') + '</article>'
        : '<p class="empty-state">Complete the application below to request rental-provider approval.</p>';
    }

    var tickets = $("helpTicketsList");
    if (tickets) {
      tickets.innerHTML = state.helpTickets.length
        ? state.helpTickets.map(function (ticket) {
          return '<article class="admin-card">' +
            '<strong>' + escapeHtml(ticket.subject) + '</strong> <span class="tag tag-neutral">' +
            escapeHtml(ticket.status.replace(/_/g, " ")) + '</span><p>' + escapeHtml(ticket.message) + '</p>' +
            (ticket.adminReply ? '<p><strong>Admin reply:</strong> ' + escapeHtml(ticket.adminReply) + '</p>' : '') +
            '<small>' + escapeHtml(ticket.createdAt) + '</small></article>';
        }).join("")
        : '<p class="empty-state">You have no help requests yet.</p>';
    }

    var listings = $("usedListingsList");
    if (listings) {
      listings.innerHTML = state.usedListings.length
        ? state.usedListings.map(function (listing) {
          var isSale = listing.listingType === "sale";
          var contact = isSale && listing.status === "approved" && !Number(listing.isMine) && listing.sellerEmail
            ? '<a class="btn btn-outline btn-xs" href="mailto:' + escapeHtml(listing.sellerEmail) +
              '">Contact seller</a>'
            : "";
          var markSold = isSale && listing.status === "approved" && Number(listing.isMine)
            ? ' <button type="button" class="btn btn-outline btn-xs" data-mark-listing-sold="' +
              escapeHtml(listing.id) + '">Mark sold</button>'
            : "";
          var priceDetails = isSale
            ? '₱' + Number(listing.askingPrice).toFixed(2) + ' · For sale'
            : '₱' + Number(listing.dailyRate).toFixed(2) + '/day · ₱' +
              Number(listing.deposit).toFixed(2) + ' deposit · ' +
              escapeHtml(listing.total) + ' unit(s) · For rent';
          var statusLabel = listing.status === "approved"
            ? (isSale ? "✅ Accepted · For sale" : "✅ Accepted · Available in rentals")
            : listing.status;
          var statusTagClass = listing.status === "approved" ? "tag-success" : listing.status === "rejected" ? "tag-danger" : "tag-neutral";
          var meetupInfo = isSale && listing.meetupLocation
            ? '<p><strong>📍 Meetup station:</strong> ' + escapeHtml(listing.meetupLocation) +
              (listing.meetupDate ? ' · 📅 ' + escapeHtml(listing.meetupDate) : '') +
              (listing.meetupTime ? ' · ⏰ ' + escapeHtml(listing.meetupTime) : '') + '</p>'
            : '';
          return '<article class="admin-card"><strong>' + escapeHtml(listing.title) + '</strong> ' +
            '<span class="tag ' + statusTagClass + '">' + escapeHtml(statusLabel) + '</span><p>' +
            escapeHtml(listing.description) + '</p><p>' + priceDetails + ' · ' +
            escapeHtml(listing.condition) + ' · ' + escapeHtml(listing.seller) +
            (listing.status === "approved" ? ' (' + escapeHtml(listing.studentId) + ')' : '') +
            '</p>' + meetupInfo + (listing.adminNote ? '<p><strong>Admin note:</strong> ' +
              escapeHtml(listing.adminNote) + '</p>' : '') + contact + markSold + '</article>';
        }).join("")
        : '<p class="empty-state">You have no item listings yet.</p>';
    }
  }

  function renderAdminHelp() {
    var campusVerifications = $("adminCampusVerifications");
    if (campusVerifications) {
      var idCard = campusVerifications.closest(".admin-card");
      if (idCard) idCard.classList.toggle("hidden", !(state.user && state.user.isOwner));
      var verificationRows = state.adminData.campusVerifications || [];
      campusVerifications.innerHTML = !state.adminData.campusVerificationOwner
        ? '<p class="empty-state">Only the system owner can review campus ID images.</p>'
        : verificationRows.length
          ? verificationRows.map(function (verification) {
            return '<article class="admin-card">' +
              '<strong>' + escapeHtml(verification.name) + '</strong> ' +
              '<span class="tag tag-warning">Pending verification</span>' +
              '<p>School ID: ' + escapeHtml(verification.studentId) +
              ' · ' + escapeHtml(verification.email) +
              ' · ' + escapeHtml(verification.phone) +
              '<br>' + escapeHtml(verification.program) +
              '<br>Submitted: ' + escapeHtml(verification.createdAt) + '</p>' +
              '<p><a href="' + escapeHtml(verification.photoUrl) +
              '" target="_blank" rel="noopener">View student ID image</a></p>' +
              '<button type="button" class="btn btn-primary btn-xs" data-review-campus-verification="' +
              escapeHtml(verification.userId) + '" data-verification-decision="approved">Verify &amp; allow login</button> ' +
              '<button type="button" class="btn btn-danger btn-xs" data-review-campus-verification="' +
              escapeHtml(verification.userId) + '" data-verification-decision="rejected">Reject</button>' +
              '</article>';
          }).join("")
          : '<p class="empty-state">No student IDs are waiting for verification.</p>';
    }

    var providerApplications = $("adminRentalProviderApplications");
    if (providerApplications) {
      providerApplications.innerHTML = state.adminData.rentalProviderApplications.length
        ? state.adminData.rentalProviderApplications.map(function (application) {
          var actions = (application.status === "pending"
            ? '<button type="button" class="btn btn-primary btn-xs" data-review-provider-application="' +
              escapeHtml(application.id) + '" data-provider-decision="approved">Approve rental provider</button> ' +
              '<button type="button" class="btn btn-danger btn-xs" data-review-provider-application="' +
              escapeHtml(application.id) + '" data-provider-decision="rejected">Reject</button> '
            : '<button type="button" class="btn btn-outline btn-xs" data-undo-provider-application="' +
              escapeHtml(application.id) + '">Undo</button> ') +
            '<button type="button" class="btn btn-danger btn-xs" data-delete-provider-application="' +
              escapeHtml(application.id) + '">Delete</button>';
          return '<article class="admin-card"><strong>#' + escapeHtml(application.id) + ' · ' +
            escapeHtml(application.name) + '</strong> <span class="tag tag-neutral">' +
            escapeHtml(application.status) + '</span><p>' + escapeHtml(application.studentId) +
            ' · ' + escapeHtml(application.email) + ' · ' + escapeHtml(application.phone) +
            '</p><p>' + escapeHtml(application.school) + ' · ' + escapeHtml(application.program) +
            ' · ' + escapeHtml(application.yearLevel) +
            (application.section ? ' · ' + escapeHtml(application.section) : '') +
            '</p><p>Enrollment, active email, Terms, rental policy, and deposit policy confirmed.</p>' +
            '<p><a href="' + escapeHtml(application.photoUrl) +
            '" target="_blank" rel="noopener">View student ID verification</a></p>' +
            (application.reviewNote ? '<p><strong>Review note:</strong> ' +
              escapeHtml(application.reviewNote) + '</p>' : '') +
            actions + '</article>';
        }).join("")
        : '<p class="empty-state">No rental provider applications have been submitted.</p>';
    }

    var tickets = $("adminSupportTickets");
    if (tickets) {
      tickets.innerHTML = state.adminData.tickets.length
        ? state.adminData.tickets.map(function (ticket) {
          var st = ticket.status === "open" ? "pending" : ticket.status;
          var stClass = (st === "resolved" || st === "closed") ? "tag-success"
            : st === "in_progress" ? "tag-primary" : "tag-warning";
          var stLabel = st.replace(/_/g, " ").replace(/\b\w/g, function (c) { return c.toUpperCase(); });
          return '<article class="admin-card"><strong>#' + escapeHtml(ticket.id) + ' · ' +
            escapeHtml(ticket.subject) + '</strong> <span class="tag ' + stClass + '">' +
            escapeHtml(stLabel) + '</span><p>' +
            escapeHtml(ticket.student) + ' (' + escapeHtml(ticket.studentId) + ')</p><p>' +
            escapeHtml(ticket.message) + '</p>' +
            (ticket.adminReply ? '<p><strong>Last reply:</strong> ' +
              escapeHtml(ticket.adminReply) + '</p>' : '') +
            '<div class="btn-group" style="align-items:center;flex-wrap:wrap;">' +
            '<select class="btn btn-outline btn-xs" data-ticket-status="' + escapeHtml(ticket.id) + '" aria-label="Ticket status">' +
              '<option value="pending"' + (st === "pending" ? " selected" : "") + '>Pending</option>' +
              '<option value="in_progress"' + (st === "in_progress" ? " selected" : "") + '>In Progress</option>' +
              '<option value="resolved"' + (st === "resolved" ? " selected" : "") + '>Resolved</option>' +
              '<option value="closed"' + (st === "closed" ? " selected" : "") + '>Closed</option>' +
            '</select> ' +
            '<button type="button" class="btn btn-primary btn-xs" data-reply-ticket="' +
            escapeHtml(ticket.id) + '">Reply</button> ' +
            '<button type="button" class="btn btn-danger btn-xs" data-remove-ticket="' +
            escapeHtml(ticket.id) + '">Remove</button>' +
            '</div></article>';
        }).join("")
        : '<p class="empty-state">No help requests have been submitted.</p>';
    }
    var listings = $("adminUsedListings");
    if (listings) {
      listings.innerHTML = state.adminData.listings.length
        ? state.adminData.listings.map(function (listing) {
          var actions = (listing.status === "pending"
            ? '<button type="button" class="btn btn-primary btn-xs" data-review-listing="' +
              escapeHtml(listing.id) + '" data-listing-decision="approved">Approve</button> ' +
              '<button type="button" class="btn btn-danger btn-xs" data-review-listing="' +
              escapeHtml(listing.id) + '" data-listing-decision="rejected">Reject</button> '
            : '<span class="tag tag-neutral">' + escapeHtml(listing.status) + '</span> ') +
            '<button type="button" class="btn btn-danger btn-xs" data-remove-listing="' +
            escapeHtml(listing.id) + '">Remove</button>';
          var isSale = listing.listingType === "sale";
          var sellerPhone = String(listing.sellerPhone || "").trim();
          var sellerPhoneForLink = sellerPhone.replace(/[^\d+]/g, "");
          var sellerPhoneContact = sellerPhoneForLink
            ? '<a href="tel:' + escapeHtml(sellerPhoneForLink) + '">' + escapeHtml(sellerPhone) + '</a>'
            : "Phone unavailable";
          var listingSummary = isSale
            ? '₱' + Number(listing.askingPrice).toFixed(2) + ' · For sale'
            : '₱' + Number(listing.dailyRate).toFixed(2) + '/day · ₱' +
              Number(listing.deposit).toFixed(2) + ' deposit · ' +
              escapeHtml(listing.total) + ' units · For rent (' + escapeHtml(listing.category) + ')';
          return '<article class="admin-card"><strong>#' + escapeHtml(listing.id) + ' · ' +
            escapeHtml(listing.title) + '</strong><p>' + escapeHtml(listing.seller) + ' (' +
            escapeHtml(listing.studentId) + ', ' + escapeHtml(listing.sellerEmail) + ')<br><strong>Phone:</strong> ' +
            sellerPhoneContact + '</p><p>' +
            escapeHtml(listing.description) + '</p><p>' + listingSummary + ' · ' + escapeHtml(listing.condition) +
            ' · ' + escapeHtml(listing.date) + '</p>' +
            (listing.meetupLocation ? '<p><strong>📍 Meetup location:</strong> ' + escapeHtml(listing.meetupLocation) + '</p>' : '') +
            (listing.meetupDate ? '<p><strong>📅 Pickup date:</strong> ' + escapeHtml(listing.meetupDate) + '</p>' : '') +
            (listing.meetupTime ? '<p><strong>⏰ Pickup time:</strong> ' + escapeHtml(listing.meetupTime) + '</p>' : '') +
            (listing.adminNote
              ? '<p><strong>Review note:</strong> ' + escapeHtml(listing.adminNote) + '</p>' : '') +
            actions + '</article>';
        }).join("")
        : '<p class="empty-state">No student item listings have been submitted.</p>';
    }
  }

  function openMarkReturnModal(rentalId) {
    var rental = null;
    for (var i = 0; i < state.myLoans.length; i++) {
      if (String(state.myLoans[i].id) === String(rentalId)) { rental = state.myLoans[i]; break; }
    }
    if (!rental) return;
    $("mrRentalId").value = rental.id;
    $("mrItemStudent").value = "LN-" + rental.id + ": " + (rental.itemName || "Item") + " (" + (rental.student || state.user.name || "Student") + ")";
    $("mrReturnStation").value = "";
    $("mrCondition").value = "Good";
    $("mrNotes").value = "";
    showModal("returnModal");
  }

  function openTimeOverrideModal(rentalId) {
    var rental = null;
    for (var i = 0; i < state.myLoans.length; i++) {
      if (String(state.myLoans[i].id) === String(rentalId)) { rental = state.myLoans[i]; break; }
    }
    if (!rental) return;
    $("toRentalId").value = rental.id;
    $("toItemStudent").value = "LN-" + rental.id + ": " + (rental.itemName || "Item") + " (" + (rental.student || state.user.name || "Student") + ")";
    if ($("toPickupTime")) $("toPickupTime").value = rental.pickupTime || "10:00 AM – 12:00 PM";
    if ($("toDueDate")) $("toDueDate").value = rental.dueDate || todayPhilippines();
    if ($("toReturnTime")) $("toReturnTime").value = rental.returnTime || (state.settings.hubCloseTime || "05:00 PM");
    showModal("timeOverrideModal");
  }

  function nowMinutesPhilippines() {
    var parts = new Intl.DateTimeFormat("en-US", {
      timeZone: "Asia/Manila", hour: "2-digit", minute: "2-digit", hour12: false
    }).formatToParts(new Date());
    var h = 0, m = 0;
    parts.forEach(function (p) {
      if (p.type === "hour") h = parseInt(p.value, 10) % 24;
      if (p.type === "minute") m = parseInt(p.value, 10);
    });
    return h * 60 + m;
  }

  function syncPickupSlots() {
    var sel = $("rentPickupTime");
    if (!sel) return;
    var isToday = $("rentStartDate").value === todayPhilippines();
    var now = nowMinutesPhilippines();
    var firstOpen = null;
    Array.prototype.forEach.call(sel.options, function (o) {
      var mt = /-\s*(\d{1,2}):(\d{2})\s*(AM|PM)\s*$/i.exec(o.value);
      var end = mt ? ((parseInt(mt[1], 10) % 12) + (mt[3].toUpperCase() === "PM" ? 12 : 0)) * 60 + parseInt(mt[2], 10) : 0;
      o.disabled = !!(isToday && mt && end <= now);
      if (!o.disabled && !firstOpen) firstOpen = o;
    });
    if (sel.options[sel.selectedIndex] && sel.options[sel.selectedIndex].disabled && firstOpen) {
      sel.value = firstOpen.value;
    }
  }

  function openRentModal(itemId) {
    if (state.loggedIn) {
      loadRentals().then(function () {
        if (!state.rentalEligibility.eligible) {
          renderRentalEligibilityWarning();
          showToast("Rental request blocked: " + state.rentalEligibility.reasons.join(" "), "error");
          return;
        }
        showRentModalForItem(itemId);
      }).catch(showRequestError);
      return;
    }
    showRentModalForItem(itemId);
  }

  function showRentModalForItem(itemId) {
    var item = null;
    for (var i = 0; i < state.inventory.length; i++) {
      if (state.inventory[i].id === itemId) { item = state.inventory[i]; break; }
    }
    if (!item) return;

    $("rentItemId").value = item.id;
    $("rentModalTitle").textContent = "Rent: " + item.name;
    $("rentItemSummary").innerHTML = '<strong>' + escapeHtml(item.name) + '</strong><br/>' +
      '<span style="font-size:0.82rem;color:var(--text-muted);">' + escapeHtml(item.desc) + '</span>';

    if (state.loggedIn) {
      $("rentName").value = state.user.name;
      $("rentSid").value = state.user.studentId;
      $("rentPhone").value = state.user.phone || "";
    }
    $("rentPickupStation").value = "";
    $("rentDays").value = "1";
    $("rentDays").max = String(state.settings.maxDuration);
    $("rentStartDate").min = todayPhilippines();
    $("rentStartDate").value = todayPhilippines();

    syncPickupSlots();
    updateRentCost(item);
    checkDurationLimit();
    updateRentAvailability();
    showModal("rentModal");
  }

  function flashDurationWarning(customMsg) {
    var warnBox = $("rentDurationWarning");
    var daysInput = $("rentDays");
    if (daysInput) {
      daysInput.classList.remove("input-error-shake");
      void daysInput.offsetWidth;
      daysInput.classList.add("input-error-shake");
      daysInput.style.borderColor = "#dc2626";
      daysInput.style.boxShadow = "0 0 0 3px rgba(220, 38, 38, 0.25)";
      setTimeout(function () {
        daysInput.style.borderColor = "";
        daysInput.style.boxShadow = "";
      }, 3000);
    }
    if (warnBox) {
      warnBox.className = "duration-warning warn-red warn-pulse";
      if (customMsg) {
        warnBox.innerHTML = "<span><strong>DURATION LIMIT:</strong> " + customMsg + "</span>";
      }
    }
  }

  function blockRentForm(title, message) {
    var status = $("rentAvailability");
    var warnBox = $("rentDurationWarning");
    var submitButton = $("btnSubmitRent") || document.querySelector("#rentForm button[type='submit']");
    if (status) status.textContent = message;
    if (warnBox) {
      warnBox.className = "duration-warning warn-red";
      warnBox.innerHTML = "<span><strong>" + escapeHtml(title) + ":</strong> " + escapeHtml(message) + "</span>";
    }
    if (submitButton) {
      submitButton.disabled = true;
      submitButton.classList.add("btn-disabled");
      submitButton.setAttribute("aria-disabled", "true");
      submitButton.title = message;
    }
  }

  function handleRentSubmitAttempt(e) {
    var startDateInput = $("rentStartDate");
    var block = rentOrderBlock(startDateInput ? startDateInput.value : "");
    if (block) {
      if (e) { e.preventDefault(); e.stopPropagation(); }
      blockRentForm(block.title, block.message);
      showToast(block.message, "error");
      return false;
    }

    var daysInput = $("rentDays");
    var days = parseInt(daysInput ? daysInput.value : "1", 10);
    var maxDays = Number(state.settings.maxDuration) || 14;

    if (isNaN(days) || days < 1) {
      if (e) { e.preventDefault(); e.stopPropagation(); }
      showToast("[!] Invalid Duration: Please enter at least 1 day.", "error");
      flashDurationWarning("Rental duration must be at least 1 day.");
      if (daysInput) daysInput.focus();
      return false;
    }

    if (days > maxDays) {
      if (e) { e.preventDefault(); e.stopPropagation(); }
      showToast("[!] Rental Limit: Maximum is " + maxDays + " day(s). You entered " + days + " days. Please reduce to " + maxDays + " or fewer.", "error");
      flashDurationWarning("Daanbantayan Campus rental limit is " + maxDays + " day(s). You entered " + days + " days. Please reduce your duration to " + maxDays + " or fewer days to proceed.");
      if (daysInput) daysInput.focus();
      return false;
    }

    return true;
  }

  function checkDurationLimit() {
    var warnBox = $("rentDurationWarning");
    var daysInput = $("rentDays");
    if (!daysInput) return true;
    var days = parseInt(daysInput.value, 10);
    var maxDays = Number(state.settings.maxDuration) || 14;
    var submitButton = $("btnSubmitRent") || document.querySelector("#rentForm button[type='submit']");

    function lockBtn(msg) {
      if (submitButton) {
        submitButton.classList.add("btn-disabled");
        submitButton.setAttribute("aria-disabled", "true");
        submitButton.title = msg;
      }
    }
    function unlockBtn() {
      if (submitButton) {
        submitButton.classList.remove("btn-disabled");
        submitButton.removeAttribute("aria-disabled");
        submitButton.removeAttribute("title");
      }
    }

    if (isNaN(days) || days < 1) {
      if (warnBox) {
        warnBox.className = "duration-warning warn-red";
        warnBox.innerHTML = "<span>\xE2\x9A\xA0\xEF\xB8\x8F <strong>Invalid Duration:</strong> Please enter at least 1 day.</span>";
      }
      lockBtn("Enter at least 1 day.");
      return false;
    }

    if (days > maxDays) {
      if (warnBox) {
        warnBox.className = "duration-warning warn-red warn-pulse";
        warnBox.innerHTML = "<span><strong>Duration Limit Exceeded:</strong> The admin set a maximum of <strong>" + maxDays + " day(s)</strong>. You entered <strong>" + days + " days</strong>. Please change to <strong>" + maxDays + " or fewer days</strong>.</span>";
      }
      lockBtn("Max rental is " + maxDays + " days. You entered " + days + ".");
      return false;
    }

    if (days === maxDays) {
      if (warnBox) {
        warnBox.className = "duration-warning warn-amber";
        warnBox.innerHTML = "<span>\xE2\x9A\xA0\xEF\xB8\x8F <strong>At Maximum Duration (" + days + " days):</strong> This is the Daanbantayan Campus rental limit. Equipment must be returned before <strong>05:00 PM</strong> on the due date.</span>";
      }
      unlockBtn();
      return true;
    }

    if (warnBox) {
      warnBox.className = "duration-warning hidden";
      warnBox.innerHTML = "";
    }
    unlockBtn();
    return true;
  }

  function updateRentCost(item) {
    var days = parseInt($("rentDays").value) || 1;
    var fee = days * item.dailyRate;
    var deposit = Math.round(fee * state.settings.depositPercent) / 100;
    var total = fee + deposit;
    var startDateVal = $("rentStartDate").value || todayPhilippines();
    var dueDateVal = "";
    if (startDateVal) {
      var d = new Date(startDateVal);
      d.setDate(d.getDate() + days);
      dueDateVal = d.toISOString().slice(0, 10);
    }
    var pickupSlot = $("rentPickupTime") ? $("rentPickupTime").value : "10:00 AM – 12:00 PM";
    $("rentCost").innerHTML =
      '<div class="cost-row"><span>Daily Rate</span><span>₱' + item.dailyRate + ' × ' + days + ' days</span></div>' +
      '<div class="cost-row"><span>Pickup Schedule</span><span><strong>' + escapeHtml(startDateVal) + '</strong> (' + escapeHtml(pickupSlot) + ')</span></div>' +
      '<div class="cost-row"><span>Return Deadline</span><span><strong>' + escapeHtml(dueDateVal) + '</strong> (before 05:00 PM)</span></div>' +
      '<div class="cost-row"><span>Estimated Rental Fee</span><span>₱' + fee.toFixed(2) + '</span></div>' +
      '<div class="cost-row"><span>Refundable Security Deposit (' + state.settings.depositPercent + '%)</span><span>₱' + deposit.toFixed(2) + '</span></div>' +
      '<div class="cost-row total"><span>Estimated Total</span><span>₱' + total.toFixed(2) + '</span></div>' +
      '<p class="pickup-note">⚠ Good, Fair, or Excellent returns qualify for a full deposit refund. For damaged/lost items, staff reviews documented repair or replacement cost; no charge is automatic. Maximum rental duration: ' +
      Number(state.settings.maxDuration) + ' day(s). Rentals are served at CTU Daanbantayan Campus, Agujo, Daanbantayan, Cebu.</p>';
  }

  function updateRentAvailability() {
    var status = $("rentAvailability");
    if (!status) return;
    var submitButton = $("btnSubmitRent") || document.querySelector("#rentForm button[type='submit']");
    var itemId = $("rentItemId").value;
    var startDate = $("rentStartDate").value;
    var daysInput = $("rentDays");
    var days = parseInt(daysInput ? daysInput.value : "1", 10);
    var maxDays = Number(state.settings.maxDuration) || 30;
    var checkId = ++state.availabilityCheckId;
    var gateBlock = rentOrderBlock(startDate);
    if (gateBlock) {
      blockRentForm(gateBlock.title, gateBlock.message);
      return;
    }
    var validDuration = checkDurationLimit();
    if (!validDuration) {
      if (days > maxDays) {
        status.innerHTML = "<span style='color:#dc2626;font-weight:700;'>Duration Limit Exceeded: Maximum allowable rental duration is " + maxDays + " days. You requested " + days + " days.</span>";
      } else {
        status.innerHTML = "<span style='color:#dc2626;font-weight:700;'>⚠️ Please enter a valid rental duration (at least 1 day).</span>";
      }
      if (submitButton) {
        submitButton.classList.add("btn-disabled");
        submitButton.setAttribute("aria-disabled", "true");
        submitButton.disabled = true;
      }
      return;
    }
    if (!itemId || !startDate || !days || days < 1) {
      status.textContent = "Choose a valid rental start date and duration to check availability.";
      if (submitButton) {
        submitButton.classList.add("btn-disabled");
        submitButton.setAttribute("aria-disabled", "true");
      }
      return;
    }
    status.textContent = "Checking item availability for these dates...";
    apiRequest("availability&itemId=" + encodeURIComponent(itemId) +
      "&startDate=" + encodeURIComponent(startDate) + "&days=" + encodeURIComponent(days))
      .then(function (data) {
        if (checkId !== state.availabilityCheckId) return;
        var currentBlock = rentOrderBlock(startDate);
        if (currentBlock) {
          blockRentForm(currentBlock.title, currentBlock.message);
          return;
        }
        status.textContent = data.isAvailable
          ? data.available + " unit(s) are available for the selected dates. The administrator will confirm availability."
          : "This item is unavailable for the selected dates. Choose another date or item.";
        if (submitButton) {
          if (data.isAvailable) {
            submitButton.classList.remove("btn-disabled");
            submitButton.removeAttribute("aria-disabled");
            submitButton.disabled = false;
          } else {
            submitButton.classList.add("btn-disabled");
            submitButton.setAttribute("aria-disabled", "true");
          }
        }
      }).catch(function (error) {
        if (checkId !== state.availabilityCheckId) return;
        status.textContent = error.message || "Availability could not be checked.";
        if (submitButton) {
          submitButton.classList.add("btn-disabled");
          submitButton.setAttribute("aria-disabled", "true");
        }
      });
  }

  function applyAdminTableFilters() {
    var filters = $$("[data-admin-filter]");
    for (var i = 0; i < filters.length; i++) {
      var filter = filters[i];
      var body = $(filter.getAttribute("data-admin-filter"));
      if (!body) continue;
      var query = filter.value.trim().toLocaleLowerCase();
      Array.prototype.slice.call(body.querySelectorAll("tr")).forEach(function (row) {
        row.hidden = row.cells.length > 1 && query !== "" &&
          row.textContent.toLocaleLowerCase().indexOf(query) === -1;
      });
    }
  }

  function sortAdminTable(bodyId, button, toggle) {
    var body = $(bodyId);
    if (!body) return;
    var mode = button.getAttribute("data-sort-mode");
    var direction = button.getAttribute("data-sort-direction");
    var rows = Array.prototype.slice.call(body.querySelectorAll("tr")).filter(function (row) {
      return row.cells.length > 1;
    });
    if (mode === "latest") {
      var newestFirst = toggle ? direction !== "desc" : direction !== "asc";
      button.setAttribute("data-sort-direction", newestFirst ? "desc" : "asc");
      button.textContent = newestFirst ? "Latest ↓" : "Oldest ↑";
      rows.sort(function (a, b) {
        var aAttr = a.getAttribute("data-sort-id");
        var bAttr = b.getAttribute("data-sort-id");
        var aNum = aAttr !== null ? Number(aAttr) : (parseInt(a.cells[0].textContent.replace(/\D/g, ""), 10) || 0);
        var bNum = bAttr !== null ? Number(bAttr) : (parseInt(b.cells[0].textContent.replace(/\D/g, ""), 10) || 0);
        return newestFirst ? (bNum - aNum) : (aNum - bNum);
      });
      rows.forEach(function (row) { body.appendChild(row); });
      return;
    }
    var ascending = toggle ? direction !== "asc" : direction !== "desc";
    button.setAttribute("data-sort-direction", ascending ? "asc" : "desc");
    button.textContent = ascending ? "A–Z ↑" : "A–Z ↓";
    var column = Number(button.getAttribute("data-sort-column") || 1);
    rows.sort(function (a, b) {
      var aValue = a.cells[column].textContent.trim().toLocaleLowerCase();
      var bValue = b.cells[column].textContent.trim().toLocaleLowerCase();
      return aValue.localeCompare(bValue) * (ascending ? 1 : -1);
    });
    rows.forEach(function (row) { body.appendChild(row); });
  }

  function getRentalPaymentBalance(rental) {
    var days = Math.max(1, Math.ceil(
      (new Date(rental.dueDate) - new Date(rental.startDate)) / 86400000
    ));
    var feeTotal = Math.round(days * Number(rental.dailyRate) * 100) / 100;
    var feePaid = 0;
    var depositPaid = 0;
    state.adminData.payments.forEach(function (payment) {
      if (payment.voidedAt || String(payment.rentalId) !== String(rental.id)) return;
      if (payment.type === "rental_fee") feePaid += Number(payment.amount);
      if (payment.type === "deposit") depositPaid += Number(payment.amount);
    });
    feePaid = Math.round(feePaid * 100) / 100;
    depositPaid = Math.round(depositPaid * 100) / 100;
    return {
      feeTotal: feeTotal,
      feePaid: feePaid,
      feeRemaining: Math.max(0, Math.round((feeTotal - feePaid) * 100) / 100),
      depositTotal: Number(rental.deposit),
      depositPaid: depositPaid,
      depositRemaining: Math.max(0, Math.round((Number(rental.deposit) - depositPaid) * 100) / 100)
    };
  }

  function openRentalPaymentForm(rental) {
    var balance = getRentalPaymentBalance(rental);
    if (balance.feeRemaining <= 0.009 && balance.depositRemaining <= 0.009) {
      showToast("The rental fee and security deposit are already recorded.", "info");
      return;
    }
    $("rentalPaymentId").value = rental.id;
    $("rentalPaymentSummary").textContent =
      "LN-" + rental.id + " · " + rental.itemName +
      " — rental fee remaining ₱" + balance.feeRemaining.toFixed(2) +
      "; security deposit remaining ₱" + balance.depositRemaining.toFixed(2) +
      "; total ₱" + (balance.feeRemaining + balance.depositRemaining).toFixed(2) + ".";
    $("rentalPaymentForm").reset();
    $("rentalPaymentId").value = rental.id;
    showModal("rentalPaymentModal");
    $("rentalPaymentMethod").focus();
  }

  function populateAdminTables() {
    var iBody = $("admInventoryBody");
    if (iBody) {
      var iHtml = "";
      for (var j = 0; j < state.inventory.length; j++) {
        var inv = state.inventory[j];
        var a = inv.total - inv.rented;
        var canManageInv = Boolean(state.user && (state.user.isOwner || (inv.ownerUserId && Number(inv.ownerUserId) === Number(state.user.linkedUserId))));
        iHtml += "<tr data-sort-id='" + (Number(inv.id) || (j + 1)) + "'>" +
          "<td>AST-" + String(j + 1).padStart(3, "0") + "</td>" +
          "<td>" + escapeHtml(inv.name) + "</td>" +
          "<td><span class='tag tag-primary'>" + escapeHtml(inv.catLabel) + "</span></td>" +
          "<td>₱" + Number(inv.dailyRate).toFixed(2) + "</td>" +
          "<td>₱" + Number(inv.deposit).toFixed(2) + "</td>" +
          "<td>" + Number(inv.total) + "</td>" +
          "<td>" + a + "</td>" +
          "<td><span class='tag tag-neutral'>" + escapeHtml(inv.condition) + "</span></td>" +
          "<td>" + (canManageInv
            ? "<button type='button' class='btn btn-outline btn-xs' data-edit-inventory='" + escapeHtml(inv.id) + "'>Edit</button> <button type='button' class='btn btn-danger btn-xs' data-delete-inventory='" + escapeHtml(inv.id) + "'>Remove</button>"
            : "<span style='color:var(--text-muted);font-size:0.78rem;'>Owner only</span>") + "</td>" +
        "</tr>";
      }
      iBody.innerHTML = iHtml || '<tr><td colspan="9" class="empty-state">No rental items yet. Add an item to make it available in the catalog.</td></tr>';
    }

    var rBody = $("admRentalsBody");
    if (rBody) {
      var today2 = todayPhilippines();
      var adminOverdue = state.myLoans.filter(function(r) {
        return r.status === "active" && r.dueDate && r.dueDate < today2;
      });
      var adminBanner = $("adminOverdueBanner");
      if (adminBanner) {
        if (adminOverdue.length > 0) {
          adminBanner.innerHTML = "🚨 <strong>OVERDUE ALERT:</strong> There are <strong>" + adminOverdue.length + "</strong> overdue rental" + (adminOverdue.length > 1 ? "s" : "") + " that need immediate attention!";
          adminBanner.classList.remove("hidden");
        } else {
          adminBanner.classList.add("hidden");
        }
      }
      var rHtml = "";
      for (var k = 0; k < state.myLoans.length; k++) {
        var rq = state.myLoans[k];
        var days = Math.max(1, Math.ceil((new Date(rq.dueDate) - new Date(rq.startDate)) / 86400000));
        var fee = days * Number(rq.dailyRate);
        var paymentBalance = getRentalPaymentBalance(rq);
        var stClass = rq.status === "active" || rq.status === "approved"
          ? "tag-success" : rq.status === "pending" ? "tag-warning" : "tag-neutral";
        var isRqOverdue = rq.status === "active" && rq.dueDate && rq.dueDate < today2;
        var stClass = isRqOverdue ? "tag-danger"
          : rq.status === "active" || rq.status === "approved" ? "tag-success"
          : rq.status === "pending" ? "tag-warning" : "tag-neutral";
        var stLabel = isRqOverdue ? "⚠ OVERDUE" : rq.status;
        var actionButtons = "—";
        if (rq.status === "pending") {
          actionButtons = "<button type='button' class='btn btn-primary btn-xs' data-review-request='" +
            escapeHtml(rq.id) + "' data-decision='approve'>Approve</button> " +
            "<button type='button' class='btn btn-danger btn-xs' data-review-request='" +
            escapeHtml(rq.id) + "' data-decision='reject'>Reject</button>";
        } else if (rq.status === "approved") {
          actionButtons = paymentBalance.feeRemaining > 0.009 || paymentBalance.depositRemaining > 0.009
            ? "<button type='button' class='btn btn-outline btn-xs' data-record-rental-payment='" +
              escapeHtml(rq.id) + "'>" +
              (paymentBalance.feeRemaining > 0.009 && paymentBalance.depositRemaining > 0.009
                ? "Record fee + deposit" : "Record remaining payment") + "</button> "
            : "<span class='tag tag-success'>Fee &amp; deposit recorded</span> ";
          actionButtons +=
            "<button type='button' class='btn btn-primary btn-xs' data-pickup-rental='" +
            escapeHtml(rq.id) + "'>Verify &amp; mark picked up</button> " +
            "<button type='button' class='btn btn-danger btn-xs' data-cancel-rental='" +
            escapeHtml(rq.id) + "'>Cancel</button>";
        } else if (rq.status === "active") {
          actionButtons = "<button type='button' class='btn btn-outline btn-xs' data-return-rental='" +
            escapeHtml(rq.id) + "'>Mark returned</button>";
        }
        if (rq.status !== "returned" && rq.status !== "rejected") {
          actionButtons += " <button type='button' class='btn btn-outline btn-xs' data-adjust-time='" +
            escapeHtml(rq.id) + "' title='Adjust pickup/return time'>⏱ Time</button>";
        }
        var admPickup = rq.pickupStation ? '<br><small style="color:var(--text-muted);font-size:0.75rem;">📍 Pickup: ' + escapeHtml(rq.pickupStation) + '</small>' : '';
        if (rq.pickupTime) {
          admPickup += '<br><small style="color:var(--text-muted);font-size:0.75rem;">⏰ ' + escapeHtml(rq.pickupTime) + '</small>';
        }
        if (rq.pickedUpAt) {
          admPickup += '<br><small style="color:var(--success);font-size:0.75rem;">Dispatched: ' + escapeHtml(String(rq.pickedUpAt).slice(11, 16)) + '</small>';
        }
        var admReturn = '<br><small style="color:var(--text-muted);font-size:0.75rem;">⌛ By ' + escapeHtml(rq.returnTime || "05:00 PM") + '</small>';
        if (rq.returnStation) {
          admReturn += '<br><small style="color:var(--text-muted);font-size:0.75rem;">📍 Return: ' + escapeHtml(rq.returnStation) + '</small>';
        }
        var studentPhone = String(rq.studentPhone || "").trim();
        var phoneForLink = studentPhone.replace(/[^\d+]/g, "");
        var phoneInfo = phoneForLink
          ? '<br><a href="tel:' + escapeHtml(phoneForLink) + '">' + escapeHtml(studentPhone) + '</a>'
          : '<br><small>Phone unavailable</small>';
        rHtml += "<tr>" +
          "<td>LN-" + rq.id + "</td>" +
          "<td>" + escapeHtml(rq.student || state.user.name) + "<br><small>" +
            escapeHtml(rq.studentId || "") + "</small>" + phoneInfo + "</td>" +
          "<td>" + escapeHtml(rq.itemName) + "</td>" +
          "<td>" + escapeHtml(rq.startDate) + admPickup + " –<br>" + escapeHtml(rq.dueDate) + admReturn + " (" + days + "d)</td>" +
          "<td>₱" + fee.toFixed(2) + "</td>" +
          "<td>₱" + Number(rq.deposit).toFixed(2) + "</td>" +
          "<td>" + Math.max(0, Number(rq.availableAtDates)) + " unit(s)</td>" +
          "<td>" + (function() {
            var badge = "<span class='tag " + stClass + "'>" + escapeHtml(stLabel) + "</span>";
            if (rq.status === "returned") {
              var condColor = rq.returnCondition === "Damaged" ? "tag-danger"
                : rq.returnCondition === "Fair" ? "tag-warning" : "tag-success";
              badge += "<br><small style='font-size:0.75rem;'>Condition: <span class='tag " + condColor + "'>" +
                escapeHtml(rq.returnCondition || "Good") + "</span></small>";
              if (rq.returnNotes) {
                badge += "<br><small style='color:var(--text-muted);font-size:0.72rem;font-style:italic;'>\"" +
                  escapeHtml(rq.returnNotes) + "\"</small>";
              }
            }
            if (rq.status === "approved") {
              badge += "<br><small>Fee received ₱" + paymentBalance.feePaid.toFixed(2) +
                " / ₱" + paymentBalance.feeTotal.toFixed(2) +
                " · Deposit received ₱" + paymentBalance.depositPaid.toFixed(2) +
                " / ₱" + paymentBalance.depositTotal.toFixed(2) + "</small>";
            }
            return badge;
          })() + "</td>" +
          "<td>" + actionButtons + "</td>" +
        "</tr>";
      }
      rBody.innerHTML = rHtml || '<tr><td colspan="9" class="empty-state">No rental records.</td></tr>';
    }

    var cBody = $("admCustomersBody");
    if (cBody) {
      var cHtml = "";
      for (var m = 0; m < state.adminData.customers.length; m++) {
        var c = state.adminData.customers[m];
        var standClass = c.standing === "Good" ? "tag-success" : "tag-danger";
        cHtml += "<tr data-sort-id='" + (Number(c.id) || (m + 1)) + "'>" +
          "<td>" + escapeHtml(c.studentId) + "</td>" +
          "<td>" + escapeHtml(c.name) + "</td>" +
          "<td>" + escapeHtml(c.school) + "<br>" + escapeHtml(c.program) + "</td>" +
          "<td>" + escapeHtml(c.email) + "</td>" +
          "<td>" + c.activeRentals + "</td>" +
          "<td>—</td>" +
          "<td><span class='tag tag-neutral'>Registered</span></td>" +
        "</tr>";
      }
      cBody.innerHTML = cHtml || '<tr><td colspan="7" class="empty-state">No registered students.</td></tr>';
    }

    var pBody = $("admPaymentsBody");
    if (pBody) {
      var pHtml = "";
      var paymentTotals = { rental_fee: 0, deposit: 0, refund: 0, fine: 0 };
      for (var n = 0; n < state.adminData.payments.length; n++) {
        var p = state.adminData.payments[n];
        var amount = Number(p.amount);
        if (!p.voidedAt && Object.prototype.hasOwnProperty.call(paymentTotals, p.type)) {
          paymentTotals[p.type] += amount;
        }
        var typeLabels = { rental_fee: "Rental fee", deposit: "Deposit", refund: "Refund", fine: "Fine" };
        pHtml += "<tr>" +
          "<td>PAY-" + escapeHtml(p.id) + "</td>" +
          "<td>" + escapeHtml(p.student) + "</td>" +
          "<td>" + escapeHtml(p.item) + "</td>" +
          "<td>" + escapeHtml(typeLabels[p.type] || p.type) +
            (p.voidedAt ? " <span class='tag tag-danger'>Cancelled</span>" : "") + "</td>" +
          "<td>" + (p.voidedAt ? "<s>" : "") + "₱" + amount.toFixed(2) +
            (p.voidedAt ? "</s>" : "") +
            (p.voidReason ? "<br><small>" + escapeHtml(p.voidReason) + "</small>" : "") +
            (p.voidedAt ? "<br><small>Cancelled " + escapeHtml(p.voidedAt) + " by " +
              escapeHtml(p.voidedBy || "Administrator") + "</small>" : "") + "</td>" +
          "<td>" + escapeHtml(p.method) + "</td>" +
          "<td>" + escapeHtml(p.reference || "—") + "</td>" +
          "<td>" + escapeHtml(p.date) + "</td>" +
          "<td>" + (p.voidedAt ? "—" : "<button type='button' class='btn btn-danger btn-xs' data-void-payment='" +
            escapeHtml(p.id) + "'>Cancel</button>") + "</td>" +
        "</tr>";
      }
      pBody.innerHTML = pHtml || '<tr><td colspan="9" class="empty-state">No payment records have been recorded.</td></tr>';
      $("paymentFeesTotal").textContent = "₱" + paymentTotals.rental_fee.toFixed(2);
      $("paymentDepositsTotal").textContent = "₱" + paymentTotals.deposit.toFixed(2);
      $("paymentRefundsTotal").textContent = "₱" + paymentTotals.refund.toFixed(2);
      $("paymentFinesTotal").textContent = "₱" + paymentTotals.fine.toFixed(2);
    }

    var oBody = $("admOverdueBody");
    if (oBody) {
      var oHtml = "";
      var actualOverdue = state.adminData.overdue;
      for (var o = 0; o < actualOverdue.length; o++) {
        var ov = actualOverdue[o];
        var assessedAmount = ov.assessedAmount === null ? null : Number(ov.assessedAmount);
        var finePaid = Number(ov.finePaid) || 0;
        var overdueAssessment = assessedAmount === null
          ? "Estimate ₱" + (Number(ov.daysOverdue) * Number(state.settings.overdueRate)).toFixed(2)
          : "Assessed ₱" + assessedAmount.toFixed(2) + "<br><small>Fine payments: ₱" + finePaid.toFixed(2) + "</small>";
        oHtml += "<tr>" +
          "<td>LN-" + escapeHtml(ov.rentalId) + "</td>" +
          "<td>" + escapeHtml(ov.student || state.user.name) + "</td>" +
          "<td>" + escapeHtml(ov.item) + "</td>" +
          "<td>" + escapeHtml(ov.dueDate) + "</td>" +
          "<td><span class='text-danger'>" + escapeHtml(ov.daysOverdue) + " days</span></td>" +
          "<td>" + overdueAssessment + "</td>" +
          "<td>₱" + Number(ov.deposit).toFixed(2) + "</td>" +
          "<td><button type='button' class='btn btn-outline btn-xs' data-assess-overdue='" +
            escapeHtml(ov.rentalId) + "'>" + (assessedAmount === null ? "Assess fine" : "Update assessment") + "</button></td>" +
        "</tr>";
      }
      oBody.innerHTML = oHtml || '<tr><td colspan="8" class="empty-state">No active overdue rentals.</td></tr>';
    }

    var dBody = $("admDamageBody");
    if (dBody) {
      var dHtml = "";
      for (var q = 0; q < state.adminData.damage.length; q++) {
        var d = state.adminData.damage[q];
        var damageActions = "";
        if (d.isResolved) {
          damageActions = "<span class='tag tag-success'>Done</span>";
          if (d.allDamageAssessed && d.refundRemaining > 0.009) {
            damageActions += " <button type='button' class='btn btn-outline btn-xs' data-record-damage-refund='" +
              escapeHtml(d.id) + "'>Record refund ₱" + d.refundRemaining.toFixed(2) + "</button>";
          }
        } else {
          damageActions = "<button type='button' class='btn btn-outline btn-xs' data-assess-damage='" +
            escapeHtml(d.id) + "'>" + (d.hasAssessment ? "Update assessment" : "Assess cost") + "</button>";
          if (d.hasAssessment) {
            if (d.allDamageAssessed && d.refundRemaining > 0.009) {
              damageActions += " <button type='button' class='btn btn-outline btn-xs' data-record-damage-refund='" +
                escapeHtml(d.id) + "'>Record refund ₱" + d.refundRemaining.toFixed(2) + "</button>";
            }
            if (d.allDamageAssessed && d.fineRemaining > 0.009) {
              damageActions += " <button type='button' class='btn btn-outline btn-xs' data-record-damage-fine='" +
                escapeHtml(d.id) + "'>Record fine ₱" + d.fineRemaining.toFixed(2) + "</button>";
            }
            if (d.canMarkDone) {
              damageActions += " <button type='button' class='btn btn-primary btn-xs' data-mark-damage-done='" +
                escapeHtml(d.id) + "'>Mark Done</button>";
            } else {
              var markDoneReason = !d.allDamageAssessed
                ? "Assess every damage/loss report first."
                : "Record fine ₱" + d.fineRemaining.toFixed(2) + " before marking Done.";
              damageActions += " <button type='button' class='btn btn-outline btn-xs' disabled title='" +
                escapeHtml(markDoneReason) + "'>Mark Done</button>";
            }
          }
        }
        dHtml += "<tr>" +
          "<td>" + escapeHtml(d.incId) + "</td>" +
          "<td>" + escapeHtml(d.student) + "</td>" +
          "<td>" + escapeHtml(d.item) + "</td>" +
          "<td>" + escapeHtml(d.desc) + "</td>" +
          "<td><span class='text-danger'>" + escapeHtml(d.cost) + "</span></td>" +
          "<td><span class='tag " + (d.status === "Needs staff assessment"
            ? "tag-danger" : d.isResolved || d.canMarkDone ? "tag-success" : "tag-warning") + "'>" + escapeHtml(d.status) + "</span></td>" +
          "<td>" + escapeHtml(d.date) + (d.assessmentNotes
            ? "<br><small>" + escapeHtml(d.assessmentNotes) + "</small>" : "") + "</td>" +
          "<td>" + damageActions + "</td>" +
        "</tr>";
      }
      dBody.innerHTML = dHtml || '<tr><td colspan="8" class="empty-state">No damage or loss reports have been submitted.</td></tr>';
    }

    var uBody = $("admUsersBody");
    if (uBody) {
      var uHtml = "";
      for (var t = 0; t < state.adminData.users.length; t++) {
        var u = state.adminData.users[t];
        uHtml += "<tr data-sort-id='" + (Number(u.id) || (t + 1)) + "'>" +
          "<td>" + escapeHtml(u.name) + "</td>" +
          "<td>" + escapeHtml(u.studentId) + "</td>" +
          "<td>" + escapeHtml(u.email) + "</td>" +
          "<td>" + (u.role === "admin" ? "Administrator" : "Renter") + "</td>" +
          "<td><span class='tag tag-success'>Active</span></td>" +
          "<td>" + (Number(u.isOwner)
            ? "System owner"
            : u.role === "admin"
              ? (state.user.email && state.user.email.toLowerCase() === "rohrerz090844339@gmail.com"
                ? "<button type='button' class='btn btn-danger btn-xs' data-change-role='" +
                  escapeHtml(u.id) + "' data-next-role='student'>Revoke admin</button>"
                : "Owner-managed")
              : (state.user.email && state.user.email.toLowerCase() === "rohrerz090844339@gmail.com"
                ? "<button type='button' class='btn btn-outline btn-xs' data-change-role='" +
                  escapeHtml(u.id) + "' data-next-role='admin'>Grant admin</button>"
                : "Owner-managed")) + "</td>" +
        "</tr>";
      }
      uBody.innerHTML = uHtml || '<tr><td colspan="6" class="empty-state">No registered accounts are available.</td></tr>';
    }

    renderReport(state.currentReportTab);
    applyAdminTableFilters();
    var sortButtons = $$("[data-admin-sort]");
    for (var sb = 0; sb < sortButtons.length; sb++) {
      sortAdminTable(sortButtons[sb].getAttribute("data-admin-sort"), sortButtons[sb], false);
    }
    renderAdminHelp();
  }

  function updateAdminMetrics() {
    if (!$("adminTotalRentals")) return;
    var active = state.myLoans.filter(function (rental) { return rental.status === "active"; });
    var pending = state.myLoans.filter(function (rental) {
      return rental.status === "pending";
    });
    var dueToday = active.filter(function (rental) {
      return rental.dueDate === todayPhilippines();
    });
    $("adminTotalRentals").textContent = state.myLoans.length;
    $("adminActiveRentals").textContent = active.length;
    $("adminPendingRentals").textContent = pending.length;
    $("adminDueTodayRentals").textContent = dueToday.length;
  }

  function updateReturnOptions() {
    var select = $("retLoan");
    if (!select) return;
    var options = '<option value="">-- Select an active rental --</option>';
    for (var i = 0; i < state.myLoans.length; i++) {
      var rental = state.myLoans[i];
      if (rental.status !== "active") continue;
      options += '<option value="' + escapeHtml(rental.id) + '">LN-' + escapeHtml(rental.id) + ': ' +
        escapeHtml(rental.student || state.user.name) + " — " + escapeHtml(rental.itemName) +
        " (₱" + escapeHtml(rental.deposit) + ")</option>";
    }
    select.innerHTML = options;
  }

  function openInventoryItem(item) {
    var form = $("inventoryItemForm");
    form.reset();
    $("inventoryItemId").value = item ? item.id : "";
    $("inventoryItemModalTitle").textContent = item ? "Edit Rental Item" : "Add Rental Item";
    if (item) {
      $("inventoryItemName").value = item.name;
      $("inventoryItemCategory").value = item.category;
      $("inventoryItemCondition").value = item.condition;
      $("inventoryItemDescription").value = item.desc;
      $("inventoryItemSpecs").value = item.specs.join("\n");
      $("inventoryItemRate").value = item.dailyRate;
      $("inventoryItemDeposit").value = item.deposit;
      $("inventoryItemStock").value = item.total;
    }
    showModal("inventoryItemModal");
    $("inventoryItemName").focus();
  }

  function openDamageReport(rentalId) {
    var select = $("damageRentalId");
    var options = "";
    for (var i = 0; i < state.myLoans.length; i++) {
      var rental = state.myLoans[i];
      options += '<option value="' + escapeHtml(rental.id) + '">' +
        "LN-" + escapeHtml(rental.id) + " · " + escapeHtml(rental.itemName) +
        (rental.student ? " · " + escapeHtml(rental.student) : "") +
        " (" + escapeHtml(rental.status) + ")</option>";
    }
    if (!options) {
      showToast("There are no rentals available to attach to this report.", "error");
      return;
    }
    $("damageReportForm").reset();
    select.innerHTML = options;
    if (rentalId) select.value = String(rentalId);
    showModal("damageReportModal");
    select.focus();
  }

  function openPaymentForm(rentalId, paymentType, amount) {
    if (!state.myLoans.some(function (rental) {
      return rental.status === "approved" || rental.status === "active" || rental.status === "returned";
    }) && !(rentalId && state.adminData.damage.some(function (report) {
      return String(report.rentalId) === String(rentalId);
    }))) {
      showToast("Record a payment only after a rental exists.", "error");
      return;
    }
    $("paymentForm").reset();
    if (paymentType) $("paymentType").value = paymentType;
    updatePaymentRentalOptions();
    if (rentalId) $("paymentRentalId").value = String(rentalId);
    if (amount !== undefined && amount !== null) $("paymentAmount").value = Number(amount).toFixed(2);
    showModal("paymentModal");
    $("paymentRentalId").focus();
  }

  function updatePaymentRentalOptions() {
    var type = $("paymentType").value;
    var rentals = state.myLoans.filter(function (rental) {
      if (type === "refund") return rental.status === "returned";
      if (type === "fine") return rental.status === "active" || rental.status === "returned";
      return rental.status === "approved" || rental.status === "active";
    });
    var pendingRefundRentals = [];
    (state.adminData.damage || []).forEach(function (report) {
      var isEligible = type === "refund"
        ? report.rentalStatus === "returned"
        : type === "fine"
          ? report.rentalStatus === "active" || report.rentalStatus === "returned"
          : false;
      var alreadyIncluded = rentals.some(function (rental) {
        return String(rental.id) === String(report.rentalId);
      });
      if (isEligible && !alreadyIncluded) {
        rentals.push({
          id: report.rentalId,
          student: report.student,
          itemName: report.item,
          status: report.rentalStatus
        });
      } else if (type === "refund" && report.rentalStatus !== "returned" &&
          !pendingRefundRentals.some(function (rental) {
            return String(rental.id) === String(report.rentalId);
          })) {
        pendingRefundRentals.push({
          id: report.rentalId,
          student: report.student,
          itemName: report.item,
          status: report.rentalStatus
        });
      }
    });
    var rentalOptions = rentals.map(function (rental) {
      return '<option value="' + escapeHtml(rental.id) + '">LN-' + escapeHtml(rental.id) +
        " · " + escapeHtml(rental.student || state.user.name) + " · " +
        escapeHtml(rental.itemName) + " (" + escapeHtml(rental.status) + ")</option>";
    }).join("");
    if (type === "refund") {
      rentalOptions += pendingRefundRentals.map(function (rental) {
        return '<option value="" disabled>LN-' + escapeHtml(rental.id) +
          " · " + escapeHtml(rental.student || state.user.name) + " · " +
          escapeHtml(rental.itemName) + " (" + escapeHtml(rental.status) +
          " — mark returned before refund)</option>";
      }).join("");
    }
    $("paymentRentalId").innerHTML = rentals.length || pendingRefundRentals.length
      ? '<option value="">-- Select a rental --</option>' + rentalOptions
      : '<option value="">No eligible rentals for this record type</option>';
    $("paymentRentalId").disabled = rentals.length === 0;
    $("paymentForm").querySelector("button[type='submit']").disabled = rentals.length === 0;
  }

  function updateNotifBadge(count) {
    var b = $("userNotifBadge");
    if (!b) return;
    if (count > 0) {
      b.textContent = count > 99 ? "99+" : count;
      b.classList.remove("hidden");
      b.classList.add("has-unread");
    } else {
      b.classList.add("hidden");
      b.classList.remove("has-unread");
    }
  }

  function fetchNotificationCount() {
    if (!state.loggedIn || state.adminMode) return;
    apiRequest("notifications").then(function (data) {
      var notifications = data.notifications || [];
      var unread = 0;
      for (var i = 0; i < notifications.length; i++) {
        if (Number(notifications[i].unread)) unread++;
      }
      updateNotifBadge(unread);
    }).catch(function () {});
  }

  function openUserNotifications() {
    updateNotifBadge(0);
    apiRequest("notifications").then(function (data) {
      var notifications = data.notifications || [];
      var list = $("userNotificationsList");
      list.innerHTML = notifications.length
        ? notifications.map(function (notice) {
          return '<article class="notification-entry' + (Number(notice.unread) ? " unread" : "") + '">' +
            "<strong>" + escapeHtml(notice.subject) + "</strong>" +
            "<p>" + escapeHtml(notice.message) + "</p>" +
            "<time>" + escapeHtml(notice.date) + "</time></article>";
        }).join("")
        : '<p class="empty-state">You have no notifications.</p>';
      showModal("userNotificationsModal");
      return apiRequest("notifications-read", { method: "PATCH" });
    }).catch(showRequestError);
  }


  function init() {
    applyTheme(localStorage.getItem("paldo-theme") === "dark" ? "dark" : "light");
    renderHomeFeatured("all");
    var initialLoads = [
      loadInventory().catch(showRequestError),
      loadSettings().catch(showRequestError)
    ];

    document.addEventListener("change", function (e) {
      if (e.target.matches("[data-ticket-status]")) {
        var stSelect = e.target;
        var tId = stSelect.getAttribute("data-ticket-status");
        var nextStatus = stSelect.value;
        apiRequest("support-ticket", {
          method: "PATCH",
          body: { id: tId, status: nextStatus }
        }).then(function () {
          showToast("Ticket status updated and student notified in-app.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
      }
    });

    document.addEventListener("input", function (e) {
      if (e.target.matches("[data-admin-filter]")) applyAdminTableFilters();
    });
    initialLoads.push(apiRequest("me").then(function (data) {
      if (data.admin) {
        applyUser(data.admin);
        state.loggedIn = true;
        state.user = data.admin;
        return enterAdmin();
      } else if (data.user) {
        loginUser(data.user);
        return Promise.all([loadRentals(), loadSettings()]);
      }
    }).catch(showRequestError));
    Promise.all(initialLoads).then(hidePageLoader);



    document.addEventListener("click", function (e) {
      var t = e.target;

      var passwordToggle = t.closest("[data-toggle-password]");
      if (passwordToggle) {
        var passwordInput = $(passwordToggle.getAttribute("data-toggle-password"));
        var showingPassword = passwordInput.type === "password";
        passwordInput.type = showingPassword ? "text" : "password";
        passwordToggle.setAttribute("aria-label", (showingPassword ? "Hide " : "Show ") +
          (passwordInput.id === "regConfirm" ? "confirm password" : "password"));
        passwordToggle.setAttribute("aria-pressed", String(showingPassword));
        return;
      }

      if (!t.closest(".user-menu-wrap") && $("userProfileMenu")) {
        $("userProfileMenu").classList.add("hidden");
        if ($("userPill")) $("userPill").setAttribute("aria-expanded", "false");
      }

      if (t.matches("[data-admin-sort]")) {
        sortAdminTable(t.getAttribute("data-admin-sort"), t, true);
        return;
      }

      if (t.matches("[data-void-payment]")) {
        var paymentId = t.getAttribute("data-void-payment");
        var voidReason = window.prompt("Why is this payment record incorrect? It will remain in history but be excluded from totals.");
        if (voidReason === null) return;
        if (!voidReason.trim()) {
          showToast("Enter a reason to cancel this payment.", "error");
          return;
        }
        apiRequest("payment-void", {
          method: "PATCH",
          body: { id: paymentId, reason: voidReason.trim() }
        }).then(function () {
          showToast("Payment record cancelled and removed from totals.", "success");
          return Promise.all([loadAdminOperations(), loadDamageReports()]);
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-reply-ticket]")) {
        var ticketId = t.getAttribute("data-reply-ticket");
        var reply = window.prompt("Write a reply to this student's help request:");
        if (reply === null) return;
        if (!reply.trim()) {
          showToast("Enter a reply before saving.", "error");
          return;
        }
        var ticketStatus = window.confirm("Mark this ticket as Resolved? Click Cancel to set it to In Progress.")
          ? "resolved" : "in_progress";
        apiRequest("support-ticket", {
          method: "PATCH",
          body: { id: ticketId, reply: reply.trim(), status: ticketStatus }
        }).then(function () {
          showToast("Reply saved and the student was notified in-app.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-review-listing]")) {
        var listingId = t.getAttribute("data-review-listing");
        var listingDecision = t.getAttribute("data-listing-decision");
        var listingNote = window.prompt(listingDecision === "approved"
          ? "Optional note for this seller:" : "Reason for rejecting this listing:");
        if (listingNote === null) return;
        if (listingDecision === "rejected" && !listingNote.trim()) {
          showToast("Enter a reason before rejecting a listing.", "error");
          return;
        }
        var meetupPrompt = "";
        var meetupDatePrompt = "";
        var meetupTimePrompt = "";
        if (listingDecision === "approved") {
          var mInput = window.prompt("Optional campus meetup station: CODETECH office, SSG office, Kalambuan Gymnatorium, University Library, Tmf Office, Smart Room, Student Lounge, Canteen, ROTC building, Education building, COTE building, or Administration Building. Leave blank to keep the student's station:");
          if (mInput === null) return;
          meetupPrompt = mInput.trim();
          var mdInput = window.prompt("Optional pickup date YYYY-MM-DD (leave blank to keep student's date):");
          if (mdInput === null) return;
          meetupDatePrompt = mdInput.trim();
          var mtInput = window.prompt("Optional pickup time e.g. 02:00 PM (leave blank to keep student's time):");
          if (mtInput === null) return;
          meetupTimePrompt = mtInput.trim();
        }
        apiRequest("used-listing", {
          method: "PATCH",
          body: { id: listingId, status: listingDecision, note: listingNote.trim(), meetupLocation: meetupPrompt, meetupDate: meetupDatePrompt, meetupTime: meetupTimePrompt }
        }).then(function () {
          showToast(listingDecision === "approved" ? "Listing approved." : "Listing rejected.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-remove-ticket]")) {
        var removeTicketId = t.getAttribute("data-remove-ticket");
        if (!window.confirm("Remove support request #" + removeTicketId + "? This cannot be undone.")) return;
        apiRequest("support-ticket", {
          method: "DELETE",
          body: { id: removeTicketId }
        }).then(function () {
          showToast("Support request #" + removeTicketId + " removed.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-remove-listing]")) {
        var removeListingId = t.getAttribute("data-remove-listing");
        if (!window.confirm("Remove student item listing #" + removeListingId + "? This cannot be undone.")) return;
        apiRequest("used-listing", {
          method: "DELETE",
          body: { id: removeListingId }
        }).then(function () {
          showToast("Student item listing #" + removeListingId + " removed.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-undo-provider-application]")) {
        var undoAppId = t.getAttribute("data-undo-provider-application");
        if (!window.confirm("Undo decision and move this application back to pending?")) return;
        apiRequest("rental-provider-application-review", {
          method: "PATCH",
          body: { id: undoAppId, decision: "pending" }
        }).then(function () {
          showToast("Application moved back to pending review.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-delete-provider-application]")) {
        var delAppId = t.getAttribute("data-delete-provider-application");
        if (!window.confirm("Delete this rental provider application record?")) return;
        apiRequest("rental-provider-application", {
          method: "DELETE",
          body: { id: delAppId }
        }).then(function () {
          showToast("Rental provider application deleted.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-review-campus-verification]")) {
        var verificationUserId = t.getAttribute("data-review-campus-verification");
        var verificationDecision = t.getAttribute("data-verification-decision");
        var verificationNote = verificationDecision === "rejected"
          ? window.prompt("Reason for not approving this student ID:")
          : "";
        if (verificationNote === null) return;
        if (verificationDecision === "rejected" && !verificationNote.trim()) {
          showToast("Enter a reason so the student knows what to do next.", "error");
          return;
        }
        if (verificationDecision === "approved" &&
            !window.confirm("Confirm that this ID verifies enrollment at CTU Daanbantayan Campus and allow the student to log in?")) return;
        apiRequest("campus-verification-review", {
          method: "PATCH",
          body: {
            userId: verificationUserId,
            decision: verificationDecision,
            note: verificationNote.trim()
          }
        }).then(function () {
          showToast(verificationDecision === "approved"
            ? "Campus ID verified. The student can now log in."
            : "Campus ID was not approved. The student will see the review note when attempting to log in.", "success");
          return loadAdminUsers();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-review-provider-application]")) {
        var providerApplicationId = t.getAttribute("data-review-provider-application");
        var providerDecision = t.getAttribute("data-provider-decision");
        var providerNote = window.prompt(providerDecision === "approved"
          ? "Optional note for the applicant:" : "Reason for rejecting this application:");
        if (providerNote === null) return;
        if (providerDecision === "rejected" && !providerNote.trim()) {
          showToast("Enter a reason before rejecting an application.", "error");
          return;
        }
        if (providerDecision === "approved" &&
            !window.confirm("Approve this student as a rental provider and automatically grant them Admin access for their own items?")) return;
        apiRequest("rental-provider-application-review", {
          method: "PATCH",
          body: {
            id: providerApplicationId,
            decision: providerDecision,
            note: providerNote.trim()
          }
        }).then(function () {
          showToast(providerDecision === "approved"
            ? "Rental provider approved and granted Admin access."
            : "Rental provider application rejected.", "success");
          return Promise.all([loadAdminOperations(), loadAdminUsers()]);
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-change-role]")) {
        var accountId = t.getAttribute("data-change-role");
        var nextRole = t.getAttribute("data-next-role");
        var roleConfirmation = nextRole === "admin"
          ? "Grant this student administrator access? Only the system owner can revoke it."
          : "Revoke this administrator's access? They will lose admin access immediately.";
        if (!window.confirm(roleConfirmation)) return;
        apiRequest("admin-role", {
          method: "PATCH",
          body: { userId: accountId, role: nextRole }
        }).then(function () {
          showToast(nextRole === "admin" ? "Administrator access granted." : "Administrator access revoked.", "success");
          return loadAdminUsers();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-mark-listing-sold]")) {
        var soldListingId = t.getAttribute("data-mark-listing-sold");
        if (!window.confirm("Mark this listing as sold? This removes it from the public marketplace.")) return;
        apiRequest("used-listing", {
          method: "PATCH",
          body: { id: soldListingId, status: "sold" }
        }).then(function () {
          showToast("Listing marked sold.", "success");
          return loadHelpCenter();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-assess-overdue]")) {
        var overdueRentalId = t.getAttribute("data-assess-overdue");
        var overdueRecord = state.adminData.overdue.find(function (record) {
          return String(record.rentalId) === String(overdueRentalId);
        });
        if (!overdueRecord) return;
        var estimatedOverdueFine = Number(overdueRecord.daysOverdue) * Number(state.settings.overdueRate);
        var currentAssessment = overdueRecord.assessedAmount === null
          ? estimatedOverdueFine.toFixed(2) : Number(overdueRecord.assessedAmount).toFixed(2);
        var overdueFineInput = window.prompt(
          "Enter the assessed overdue fine (₱). The estimate is ₱" + estimatedOverdueFine.toFixed(2) + ". Enter 0 if no fine is warranted:",
          currentAssessment
        );
        if (overdueFineInput === null) return;
        if (!overdueFineInput.trim()) {
          showToast("Enter a non-negative overdue fine amount.", "error");
          return;
        }
        var overdueFine = Number(overdueFineInput);
        if (!Number.isFinite(overdueFine) || overdueFine < 0) {
          showToast("Enter a valid non-negative overdue fine.", "error");
          return;
        }
        apiRequest("overdue-assess", {
          method: "PATCH",
          body: { rentalId: overdueRentalId, assessedAmount: overdueFine }
        }).then(function () {
          showToast("Overdue assessment saved. Record payment before removing the renter's hold.", "success");
          return loadAdminOperations();
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-assess-damage]")) {
        var damageReportId = t.getAttribute("data-assess-damage");
        var assessedCostInput = window.prompt("Enter documented repair/replacement cost (₱). Enter 0 if no charge is warranted:");
        if (assessedCostInput === null) return;
        var assessedCost = Number(assessedCostInput);
        if (!Number.isFinite(assessedCost) || assessedCost < 0) {
          showToast("Enter a valid non-negative cost.", "error");
          return;
        }
        var assessmentNotes = window.prompt("Describe the repair/replacement basis and outcome:");
        if (assessmentNotes === null) return;
        if (!assessmentNotes.trim()) {
          showToast("Enter assessment notes.", "error");
          return;
        }
        apiRequest("damage-report-assess", {
          method: "PATCH",
          body: { id: damageReportId, assessedCost: assessedCost, notes: assessmentNotes.trim() }
        }).then(function () {
          showToast("Assessment saved. Record required settlement, then mark the case Done to clear the hold.", "success");
          return Promise.all([loadDamageReports(), loadRentals()]);
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-record-damage-refund], [data-record-damage-fine]")) {
        var settlementReportId = t.getAttribute("data-record-damage-refund") ||
          t.getAttribute("data-record-damage-fine");
        var settlementReport = state.adminData.damage.find(function (report) {
          return String(report.id) === String(settlementReportId);
        });
        if (!settlementReport) return;
        var settlementType = t.matches("[data-record-damage-refund]") ? "refund" : "fine";
        var settlementAmount = settlementType === "refund"
          ? settlementReport.refundRemaining : settlementReport.fineRemaining;
        openPaymentForm(settlementReport.rentalId, settlementType, settlementAmount);
        return;
      }

      if (t.matches("[data-mark-damage-done]")) {
        var doneReportId = t.getAttribute("data-mark-damage-done");
        apiRequest("damage-report-done", {
          method: "PATCH",
          body: { id: doneReportId }
        }).then(function (data) {
          if (data.rentalEligibility && !data.rentalEligibility.eligible) {
            showToast("Damage/loss hold cleared, but another rental hold remains: " +
              data.rentalEligibility.reasons.join(" "), "info");
          } else {
            showToast("Damage/loss case marked Done. The renter can request another item.", "success");
          }
          return Promise.all([loadDamageReports(), loadRentals()]);
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-page]") || t.closest("[data-page]")) {
        var el = t.matches("[data-page]") ? t : t.closest("[data-page]");
        navigatePage(el.getAttribute("data-page"));
        return;
      }

      if (t.matches("[data-upage]") || t.closest("[data-upage]")) {
        var uel = t.matches("[data-upage]") ? t : t.closest("[data-upage]");
        navigatePage(uel.getAttribute("data-upage"));
        return;
      }

      if (t.matches("[data-av]") || t.closest("[data-av]")) {
        var ael = t.matches("[data-av]") ? t : t.closest("[data-av]");
        navigateAdmin(ael.getAttribute("data-av"));
        return;
      }

      if (t.matches("[data-jump]") || t.closest("[data-jump]")) {
        var jel = t.matches("[data-jump]") ? t : t.closest("[data-jump]");
        navigateAdmin(jel.getAttribute("data-jump"));
        return;
      }

      if (t.matches("[data-hcat]") || t.closest("[data-hcat]")) {
        var hel = t.matches("[data-hcat]") ? t : t.closest("[data-hcat]");
        var hcat = hel.getAttribute("data-hcat");
        var hchips = $$("#homeCatChips .chip");
        for (var hc = 0; hc < hchips.length; hc++) hchips[hc].classList.toggle("active", hchips[hc] === hel);
        renderHomeFeatured(hcat);
        return;
      }

      if (t.matches("[data-ccat]") || t.closest("[data-ccat]")) {
        var cel = t.matches("[data-ccat]") ? t : t.closest("[data-ccat]");
        var ccat = cel.getAttribute("data-ccat");
        var cchips = $$("#catalogCatChips .chip");
        for (var cc = 0; cc < cchips.length; cc++) cchips[cc].classList.toggle("active", cchips[cc] === cel);
        renderCatalog("catalogGrid", ccat, $("catalogSearch") ? $("catalogSearch").value : "");
        return;
      }

      if (t.matches("[data-bcat]") || t.closest("[data-bcat]")) {
        var bel = t.matches("[data-bcat]") ? t : t.closest("[data-bcat]");
        var bcat = bel.getAttribute("data-bcat");
        var bchips = $$("#browseCatChips .chip");
        for (var bc = 0; bc < bchips.length; bc++) bchips[bc].classList.toggle("active", bchips[bc] === bel);
        renderCatalog("browseGrid", bcat, $("browseSearch") ? $("browseSearch").value : "");
        return;
      }

      if (t.matches("[data-catalog-sort]")) {
        var sortGridId = t.getAttribute("data-catalog-sort");
        state.catalogSortDescending[sortGridId] = !state.catalogSortDescending[sortGridId];
        t.textContent = state.catalogSortDescending[sortGridId] ? "Z–A ↓" : "A–Z ↑";
        var categoryFilter = document.querySelector(
          sortGridId === "catalogGrid" ? "#catalogCatChips .chip.active" : "#browseCatChips .chip.active"
        );
        var searchFilter = $(sortGridId === "catalogGrid" ? "catalogSearch" : "browseSearch");
        renderCatalog(
          sortGridId,
          categoryFilter ? categoryFilter.getAttribute(sortGridId === "catalogGrid" ? "data-ccat" : "data-bcat") : "all",
          searchFilter ? searchFilter.value : ""
        );
        return;
      }

      if (t.matches("[data-rent-id]") || t.closest("[data-rent-id]")) {
        var rel = t.matches("[data-rent-id]") ? t : t.closest("[data-rent-id]");
        openRentModal(rel.getAttribute("data-rent-id"));
        return;
      }

      if (t.matches("[data-edit-inventory]")) {
        var editItem = state.inventory.find(function (item) {
          return String(item.id) === t.getAttribute("data-edit-inventory");
        });
        if (editItem) openInventoryItem(editItem);
        return;
      }

      if (t.matches("[data-delete-inventory]")) {
        var deleteId = t.getAttribute("data-delete-inventory");
        if (!window.confirm("Delete this item from the rental inventory?")) return;
        apiRequest("inventory-delete&id=" + encodeURIComponent(deleteId), { method: "DELETE" })
          .then(loadInventory).catch(showRequestError);
        return;
      }

      if (t.matches("[data-review-request]") || t.closest("[data-review-request]")) {
        var reviewButton = t.matches("[data-review-request]") ? t : t.closest("[data-review-request]");
        var requestId = reviewButton.getAttribute("data-review-request");
        var decision = reviewButton.getAttribute("data-decision");
        if (!window.confirm((decision === "approve" ? "Approve" : "Reject") + " rental request LN-" + requestId + "?")) return;
        apiRequest("rental-request", {
          method: "PATCH",
          body: { id: requestId, decision: decision }
        }).then(function () {
          showToast(decision === "approve" ? "Rental request approved." : "Rental request rejected; the student was notified.", "success");
          return Promise.all([loadRentals(), loadInventory()]);
        }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-record-rental-payment]")) {
        var rentalPaymentId = t.getAttribute("data-record-rental-payment");
        var rentalPayment = state.myLoans.find(function (rental) {
          return String(rental.id) === String(rentalPaymentId);
        });
        if (!rentalPayment) {
          showToast("Rental not found. Refresh the rental requests and try again.", "error");
          return;
        }
        openRentalPaymentForm(rentalPayment);
        return;
      }

      if (t.matches("[data-cancel-rental]")) {
        var cancelId = t.getAttribute("data-cancel-rental");
        if (!window.confirm("Cancel approved rental LN-" + cancelId + "? The student will be notified.")) return;
        apiRequest("rental-cancel", { method: "PATCH", body: { id: cancelId } })
          .then(function () {
            showToast("Rental cancelled; the student was notified.", "success");
            return Promise.all([loadRentals(), loadInventory()]);
          }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-pickup-rental]")) {
        var pickupId = t.getAttribute("data-pickup-rental");
        apiRequest("rental-pickup", { method: "PATCH", body: { id: pickupId } })
          .then(function () {
            showToast("Payment verified and rental marked as picked up.", "success");
            return Promise.all([loadRentals(), loadInventory()]);
          }).catch(showRequestError);
        return;
      }

      if (t.matches("[data-return-rental]")) {
        var returnId = t.getAttribute("data-return-rental");
        openMarkReturnModal(returnId);
        return;
      }
      if (t.id === "btnCloseReturnModal" || t.id === "btnCancelReturnModal") {
        hideModal("returnModal");
        return;
      }

      if (t.matches("[data-adjust-time]") || t.closest("[data-adjust-time]")) {
        var adjBtn = t.matches("[data-adjust-time]") ? t : t.closest("[data-adjust-time]");
        var rId = adjBtn.getAttribute("data-adjust-time");
        openTimeOverrideModal(rId);
        return;
      }
      if (t.id === "btnCloseTimeOverride" || t.id === "btnCancelTimeOverride") {
        hideModal("timeOverrideModal");
        return;
      }
      if (t.matches("[data-report-rental]") || t.closest("[data-report-rental]")) {
        var reportButton = t.matches("[data-report-rental]") ? t : t.closest("[data-report-rental]");
        openDamageReport(reportButton.getAttribute("data-report-rental"));
        return;
      }

      if (t.id === "btnOpenLogin") { showModal("loginModal"); return; }
      if (t.id === "btnOpenForgotPassword") {
        $("forgotPasswordRequestForm").reset();
        $("forgotPasswordVerifyForm").reset();
        $("forgotPasswordResetForm").reset();
        $("forgotPasswordRequestForm").classList.remove("hidden");
        $("forgotPasswordVerifyForm").classList.add("hidden");
        $("forgotPasswordResetForm").classList.add("hidden");
        $("forgotPasswordStatus").textContent = "Enter your CTU School ID to receive a verification code at the email address registered to your account.";
        var loginIdentity = $("loginEmail").value.trim();
        $("forgotStudentId").value = loginIdentity.indexOf("@") === -1 ? loginIdentity : "";
        hideModal("loginModal");
        showModal("forgotPasswordModal");
        return;
      }
      if (t.id === "btnOpenRegister") { showModal("registerModal"); return; }
      if (t.id === "btnCloseLogin") { hideModal("loginModal"); return; }
      if (t.id === "btnCloseForgotPassword") {
        hideModal("forgotPasswordModal");
        showModal("loginModal");
        return;
      }
      if (t.id === "btnResendPasswordCode") {
        var resendButton = t;
        resendButton.disabled = true;
        resendButton.textContent = "Sending...";
        apiRequest("password-reset-request", {
          method: "POST",
          body: { studentId: $("forgotStudentId").value.trim() }
        }).then(function (data) {
          $("forgotPasswordStatus").textContent = data.message;
        }, showRequestError).then(function () {
          resendButton.disabled = false;
          resendButton.textContent = "Resend code";
        });
        return;
      }
      if (t.id === "btnCloseRegister") { hideModal("registerModal"); return; }
      if (t.id === "btnCloseRent" || t.id === "btnCancelRent") { hideModal("rentModal"); return; }
      if (t.id === "btnSwitchToRegister") { hideModal("loginModal"); showModal("registerModal"); return; }
      if (t.id === "btnSwitchToLogin") { hideModal("registerModal"); showModal("loginModal"); return; }
      if (t.id === "btnChangeForgotStudentId") {
        $("forgotPasswordVerifyForm").classList.add("hidden");
        $("forgotPasswordRequestForm").classList.remove("hidden");
        $("forgotPasswordStatus").textContent = "Enter your CTU School ID to receive a verification code at the email address registered to your account.";
        $("forgotStudentId").focus();
        return;
      }
      if (t.closest("#userPill")) {
        var profileMenu = $("userProfileMenu");
        var willOpen = profileMenu.classList.contains("hidden");
        profileMenu.classList.toggle("hidden", !willOpen);
        $("userPill").setAttribute("aria-expanded", willOpen ? "true" : "false");
        return;
      }
      if (t.id === "btnOpenProfile") { openProfileModal(); return; }
      if (t.id === "btnCloseProfile" || t.id === "btnCancelProfile") { hideModal("profileModal"); return; }
      if (t.id === "btnUserLogout") { logoutUser(); return; }
      if (t.id === "btnHeroBrowse" || t.id === "btnViewAllCatalog" || t.id === "btnHomeViewAllCatalog") { navigatePage("catalog"); return; }
      if (t.id === "btnHeroLearn") { var hs = $("howSection"); if (hs) hs.scrollIntoView({ behavior: "smooth" }); return; }
      if (t.id === "btnDashRentKit" || t.id === "btnMyRentMore" || t.id === "btnHeaderQuickRent") {
        if (state.loggedIn) navigatePage("browse");
        else showModal("loginModal");
        return;
      }
      if (t.id === "btnDiscreetAdminPortal" || t.closest("#btnDiscreetAdminPortal") || t.id === "btnFooterAdmin" || (t.id === "footerCopyright" && e.detail >= 2)) {
        if (e.preventDefault) e.preventDefault();
        showModal("adminPassModal");
        return;
      }
      if (t.id === "btnCloseAdminPass") { hideModal("adminPassModal"); return; }
      if (t.id === "btnAddInventory") { openInventoryItem(null); return; }
      if (t.id === "btnCloseInventoryItem" || t.id === "btnCancelInventoryItem") { hideModal("inventoryItemModal"); return; }
      if (t.id === "btnLogIncident") { openDamageReport(null); return; }
      if (t.id === "btnCloseDamageReport" || t.id === "btnCancelDamageReport") { hideModal("damageReportModal"); return; }
      if (t.id === "btnRecordPayment") { openPaymentForm(); return; }
      if (t.id === "btnClosePayment" || t.id === "btnCancelPayment") { hideModal("paymentModal"); return; }
      if (t.id === "btnCloseRentalPayment" || t.id === "btnCancelRentalPayment") {
        hideModal("rentalPaymentModal");
        return;
      }
      if (t.id === "btnBroadcastOverdue" || t.id === "btnDispatchOverdue" || t.closest("#btnDispatchOverdue")) {
        var overdueBtn = t.closest("button") || t;
        if (overdueBtn.disabled) return;
        if (!window.confirm("Send overdue alerts (In-App and Gmail) to all students with overdue active rentals?")) return;
        overdueBtn.disabled = true;
        apiRequest("overdue-broadcast", { method: "POST" }).then(function (data) {
          overdueBtn.disabled = false;
          if (!data.sent) {
            showToast(data.message || "There are no overdue rentals to notify.", "info");
            return;
          }
          var summary = "📢 OVERDUE NOTICES DISPATCHED!\n" +
            "• In-App Notices: " + data.recipients + " saved to student inboxes\n" +
            "• Gmail: " + (data.email_configured ? data.emails_sent + " accepted" : "Not sent — Gmail is not configured");
          alert(summary);
          showToast("Overdue in-app notices saved for " + data.recipients + " student(s); Gmail delivery status shown.", "success");
        }).catch(function (err) {
          overdueBtn.disabled = false;
          showRequestError(err);
        });
        return;
      }
      if (t.id === "btnDispatchDueToday" || t.closest("#btnDispatchDueToday")) {
        var dueBtn = t.closest("button") || t;
        if (dueBtn.disabled) return;
        if (!window.confirm("Send due-today reminders (In-App and Gmail) to all students whose rentals are due today?")) return;
        dueBtn.disabled = true;
        apiRequest("due-today-broadcast", { method: "POST" }).then(function (data) {
          dueBtn.disabled = false;
          if (!data.sent) {
            showToast(data.message || "There are no active rentals due today to notify.", "info");
            return;
          }
          var summary = "📅 DUE-TODAY REMINDERS DISPATCHED!\n" +
            "• In-App Notices: " + data.recipients + " saved to student inboxes\n" +
            "• Gmail: " + (data.email_configured ? data.emails_sent + " accepted" : "Not sent — Gmail is not configured");
          alert(summary);
          showToast("Due today reminders dispatched to " + data.recipients + " student(s).", "success");
        }).catch(function (err) {
          dueBtn.disabled = false;
          showRequestError(err);
        });
        return;
      }
      if (t.id === "btnDispatchDepositRefund" || t.closest("#btnDispatchDepositRefund")) {
        var refundBtn = t.closest("button") || t;
        if (refundBtn.disabled) return;
        if (!window.confirm("Send deposit refund receipts (In-App and Gmail) to students with returned rentals?")) return;
        refundBtn.disabled = true;
        apiRequest("deposit-refund-broadcast", { method: "POST" }).then(function (data) {
          refundBtn.disabled = false;
          showToast(data.sent
            ? data.sent + " refund receipt(s) saved in-app; Gmail: " +
              (data.email_configured ? data.emails_sent + " accepted" : "not configured")
            : data.message, data.sent ? "success" : "info");
        }).catch(function (err) {
          refundBtn.disabled = false;
          showRequestError(err);
        });
        return;
      }
      if (t.id === "userNotifBtn" || t.closest("#userNotifBtn")) { openUserNotifications(); return; }
      if (t.matches("[data-theme-toggle]") || t.closest("[data-theme-toggle]")) {
        var nextTheme = document.body.getAttribute("data-theme") === "dark" ? "light" : "dark";
        localStorage.setItem("paldo-theme", nextTheme);
        applyTheme(nextTheme);
        return;
      }
      if (t.id === "btnCloseNotifications" || t.id === "btnDismissNotifications") {
        hideModal("userNotificationsModal");
        return;
      }
      if (t.matches("[data-confirm-rental]") || t.closest("[data-confirm-rental]")) {
        var confirmRentalBtn = t.matches("[data-confirm-rental]") ? t : t.closest("[data-confirm-rental]");
        var confirmRentalId = confirmRentalBtn.getAttribute("data-confirm-rental");
        var confirmedRental = state.myLoans.find(function (rental) {
          return String(rental.id) === String(confirmRentalId);
        });
        confirmRentalBtn.disabled = true;
        apiRequest("rental-confirm", { method: "PATCH", body: { id: confirmRentalId } })
          .then(function () {
            showToast(confirmedRental && confirmedRental.status === "returned"
              ? "Return confirmation saved successfully."
              : "Rejected rental dismissed.", "success");
            return loadRentals();
          }).catch(function (err) {
            confirmRentalBtn.disabled = false;
            showRequestError(err);
          });
        return;
      }
      if (t.id === "btnRefreshAdminRentals") {
        var origLabel = t.textContent;
        var rBody = $("admRentalsBody");
        t.disabled = true;
        t.textContent = "⏳ Refreshing...";
        if (rBody) {
          rBody.innerHTML = '<tr><td colspan="9" class="empty-state">⏳ Refreshing rental requests...</td></tr>';
        }
        loadRentals()
          .then(function () { showToast("Rental requests refreshed.", "success"); })
          .catch(function (err) {
            populateAdminTables();
            showRequestError(err);
          })
          .finally(function () {
            t.disabled = false;
            t.textContent = origLabel;
          });
        return;
      }
      if (t.id === "btnRefreshUsers") {
        loadAdminUsers().then(function () { showToast("Account list refreshed.", "success"); }).catch(showRequestError);
        return;
      }
      if (t.id === "btnOpenStudentChat" || t.closest("#btnOpenStudentChat")) {
        if ($("studentChatWidget")) $("studentChatWidget").classList.remove("hidden");
        if ($("pcwChatView")) $("pcwChatView").classList.remove("hidden");
        if ($("pcwFeedbackView")) $("pcwFeedbackView").classList.add("hidden");
        if ($("helpTicketFormWrap")) $("helpTicketFormWrap").classList.add("hidden");
        if ($("btnOpenStudentChat")) $("btnOpenStudentChat").classList.add("active");
        if ($("btnToggleTicketForm")) $("btnToggleTicketForm").classList.remove("active");
        loadStudentChat().catch(showRequestError);
        if ($("studentChatInput")) $("studentChatInput").focus();
        return;
      }
      if (t.id === "btnCloseStudentChat") {
        var fbView = $("pcwFeedbackView");
        var chatView = $("pcwChatView");
        if (fbView && fbView.classList.contains("hidden")) {
          fbView.classList.remove("hidden");
          if (chatView) chatView.classList.add("hidden");
        } else {
          if ($("studentChatWidget")) $("studentChatWidget").classList.add("hidden");
          apiRequest("chat-messages&as=student", { method: "DELETE" })
            .then(function () { state.studentChatMessages = []; })
            .catch(function () {});
        }
        return;
      }
      if (t.id === "btnDownloadChatTranscript") {
        var msgs = state.studentChatMessages || [];
        var lines = ["Paldo Customer Service - Chat Transcript", "========================================", ""];
        if (!msgs.length) {
          lines.push("Paldo Virtual Agent: Hi, I'm the Paldo Virtual Agent. How can I help today?");
        } else {
          msgs.forEach(function (m) {
            lines.push("[" + (m.createdAt || "") + "] " + (m.senderName || m.senderRole) + ": " + m.message);
          });
        }
        var blob = new Blob([lines.join("\r\n")], { type: "text/plain;charset=utf-8" });
        var url = URL.createObjectURL(blob);
        var a = document.createElement("a");
        a.href = url;
        a.download = "paldo-chat-transcript.txt";
        document.body.appendChild(a);
        a.click();
        a.remove();
        window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
        showToast("Transcript downloaded.", "success");
        return;
      }
      if (t.matches(".pcw-emoji") || t.closest(".pcw-emoji")) {
        var emojiBtn = t.matches(".pcw-emoji") ? t : t.closest(".pcw-emoji");
        var allEmojis = $$(".pcw-emoji");
        for (var ei = 0; ei < allEmojis.length; ei++) allEmojis[ei].classList.remove("selected");
        emojiBtn.classList.add("selected");
        return;
      }
      if (t.matches(".pcw-dot") || t.closest(".pcw-dot")) {
        var dotBtn = t.matches(".pcw-dot") ? t : t.closest(".pcw-dot");
        var allDots = $$(".pcw-dot");
        for (var di = 0; di < allDots.length; di++) allDots[di].classList.remove("selected");
        dotBtn.classList.add("selected");
        return;
      }
      if (t.id === "btnSubmitChatFeedback") {
        var selEmoji = document.querySelector(".pcw-emoji.selected");
        if (!selEmoji) {
          showToast("Please select an emoji rating for our service.", "error");
          return;
        }
        var selEase = document.querySelector(".pcw-dot.selected");
        var selResolved = document.querySelector('input[name="pcwResolved"]:checked');
        var fbRemarksEl = $("pcwFeedbackRemarks");
        var fbPayload = {
          rating: Number(selEmoji.getAttribute("data-rating")),
          resolved: selResolved ? selResolved.value : "",
          ease: selEase ? Number(selEase.getAttribute("data-ease")) : null,
          remarks: fbRemarksEl ? fbRemarksEl.value.trim() : ""
        };
        t.disabled = true;
        apiRequest("chat-feedback", { method: "POST", body: fbPayload })
          .then(function () {
            return apiRequest("chat-messages&as=student", { method: "DELETE" });
          })
          .then(function () {
            state.studentChatMessages = [];
            showToast("Thank you for your feedback! Chat has been reset.", "success");
            if ($("studentChatWidget")) $("studentChatWidget").classList.add("hidden");
            var clearEmojis = $$(".pcw-emoji");
            for (var ce = 0; ce < clearEmojis.length; ce++) clearEmojis[ce].classList.remove("selected");
            var clearDots = $$(".pcw-dot");
            for (var cd = 0; cd < clearDots.length; cd++) clearDots[cd].classList.remove("selected");
            var radios = $$('input[name="pcwResolved"]');
            for (var cr = 0; cr < radios.length; cr++) radios[cr].checked = false;
            if (fbRemarksEl) fbRemarksEl.value = "";
          })
          .catch(showRequestError)
          .finally(function () { t.disabled = false; });
        return;
      }
      if (t.id === "btnToggleTicketForm" || t.closest("#btnToggleTicketForm")) {
        if ($("helpTicketFormWrap")) $("helpTicketFormWrap").classList.remove("hidden");
        if ($("btnToggleTicketForm")) $("btnToggleTicketForm").classList.add("active");
        if ($("btnOpenStudentChat")) $("btnOpenStudentChat").classList.remove("active");
        if ($("helpSubject")) $("helpSubject").focus();
        return;
      }
      if (t.id === "btnRefreshStudentChat" || t.closest("#btnRefreshStudentChat")) {
        var refreshStudentChatButton = t.closest("#btnRefreshStudentChat");
        var studentChatButtonTitle = refreshStudentChatButton.title;
        var studentChatButtonLabel = refreshStudentChatButton.getAttribute("aria-label");
        refreshStudentChatButton.disabled = true;
        refreshStudentChatButton.title = "Refreshing chat";
        refreshStudentChatButton.setAttribute("aria-label", "Refreshing chat");
        refreshStudentChatButton.innerHTML = "<span class='loading-spinner' aria-hidden='true'></span>";
        loadStudentChat()
          .then(function () { showToast("Chat refreshed.", "info"); })
          .catch(showRequestError)
          .finally(function () {
            refreshStudentChatButton.disabled = false;
            refreshStudentChatButton.title = studentChatButtonTitle;
            refreshStudentChatButton.setAttribute("aria-label", studentChatButtonLabel);
            refreshStudentChatButton.textContent = "↻";
          });
        return;
      }
      if (t.id === "btnResetStudentChat") {
        if (!window.confirm("Start a new chat? This clears your current messages.")) return;
        t.disabled = true;
        apiRequest("chat-messages&as=student", { method: "DELETE" })
          .then(function () {
            showToast("Chat reset.", "success");
            return loadStudentChat();
          })
          .catch(showRequestError)
          .finally(function () { t.disabled = false; });
        return;
      }
      if (t.id === "btnRefreshAdminChat") {
        var acOrig = t.textContent;
        t.disabled = true;
        t.textContent = "⏳ Refreshing...";
        loadAdminChat(state.adminChatUserId)
          .then(function () { showToast("Chat refreshed.", "info"); })
          .catch(showRequestError)
          .finally(function () {
            t.disabled = false;
            t.textContent = acOrig;
          });
        return;
      }
      if (t.id === "btnDeleteAdminChat") {
        if (!state.adminChatUserId) {
          showToast("Select a student chat first.", "error");
          return;
        }
        if (!window.confirm("Delete this student chat conversation?")) return;
        t.disabled = true;
        apiRequest("chat-messages&userId=" + encodeURIComponent(state.adminChatUserId), { method: "DELETE" })
          .then(function () {
            state.adminChatUserId = null;
            showToast("Chat deleted.", "success");
            return loadAdminChat(null);
          })
          .catch(showRequestError)
          .finally(function () { t.disabled = false; });
        return;
      }
      if (t.matches("[data-delete-feedback]")) {
        var delFbId = t.getAttribute("data-delete-feedback");
        if (!window.confirm("Remove this feedback entry?")) return;
        apiRequest("chat-feedback", { method: "DELETE", body: { id: delFbId } })
          .then(function () {
            showToast("Feedback removed.", "success");
            return loadAdminChatFeedback();
          }).catch(showRequestError);
        return;
      }
      if (t.matches("[data-chat-user]") || t.closest("[data-chat-user]")) {
        var chatBtn = t.matches("[data-chat-user]") ? t : t.closest("[data-chat-user]");
        state.adminChatUserId = chatBtn.getAttribute("data-chat-user");
        loadAdminChat(state.adminChatUserId).catch(showRequestError);
        return;
      }
      if (t.id === "btnExportReport") {
        var reportTable = $("reportContent").querySelector("table");
        if (!reportTable) {
          showToast("There is no report data to export.", "error");
          return;
        }
        var csvRows = Array.prototype.map.call(reportTable.rows, function (row) {
          return Array.prototype.map.call(row.cells, function (cell) {
            return '"' + cell.textContent.trim().replace(/"/g, '""') + '"';
          }).join(",");
        });
        var csv = "\uFEFF" + csvRows.join("\r\n");
        var downloadUrl = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }));
        var downloadLink = document.createElement("a");
        downloadLink.href = downloadUrl;
        downloadLink.download = "ctu-rental-" + state.currentReportTab + "-report.csv";
        document.body.appendChild(downloadLink);
        downloadLink.click();
        downloadLink.remove();
        window.setTimeout(function () { URL.revokeObjectURL(downloadUrl); }, 1000);
        return;
      }
      if (t.id === "btnPrintReport") { window.print(); return; }
      if (t.id === "btnAdminExit") { exitAdmin(); return; }
      if (t.id === "headerExitAdminBtn") { exitAdmin(); return; }
      if (t.id === "mobileToggle") {
        var nl = $("navLinks");
        if (nl) nl.classList.toggle("open");
        return;
      }
      if (t.id === "userMobileToggle") {
        var unl = $("userNavLinks");
        if (unl) unl.classList.toggle("open");
        return;
      }
      if (t.id === "adminMobileToggle") {
        var sb = $("adminSidebar");
        var bd = $("adminSidebarBackdrop");
        if (sb) sb.classList.toggle("open");
        if (bd) bd.classList.toggle("hidden", !sb || !sb.classList.contains("open"));
        return;
      }
      if (t.id === "adminSidebarBackdrop") {
        var sb2 = $("adminSidebar");
        if (sb2) sb2.classList.remove("open");
        t.classList.add("hidden");
        return;
      }
      if (t.id === "navBrandHome" || t.id === "userBrandHome") {
        e.preventDefault();
        if (state.loggedIn) navigatePage("dashboard");
        else navigatePage("landing");
        return;
      }

      if (t.matches("[data-rtab]") || t.closest("[data-rtab]")) {
        var rtel = t.matches("[data-rtab]") ? t : t.closest("[data-rtab]");
        var rtabs = $$("#reportTabs .chip");
        for (var rt = 0; rt < rtabs.length; rt++) rtabs[rt].classList.toggle("active", rtabs[rt] === rtel);
        var tabName = rtel.getAttribute("data-rtab");
        renderReport(tabName);
        return;
      }

      if (t.closest(".modal-overlay") && !t.closest(".modal-card")) {
        t.closest(".modal-overlay").classList.add("hidden");
        return;
      }
    });

    if ($("loginForm")) {
      $("loginForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var verificationNotice = $("loginVerificationNotice");
        verificationNotice.textContent = "";
        verificationNotice.classList.add("hidden");
        apiRequest("login", {
          method: "POST",
          body: {
            identity: $("loginEmail").value.trim(),
            password: $("loginPass").value
          }
        }).then(function (data) {
          hideModal("loginModal");
          if (data.admin) {
            applyUser(data.admin);
            state.loggedIn = true;
            state.user = data.admin;
            enterAdmin();
            showToast("Welcome to Administrator Suite, " + data.admin.name + "!", "success");
            return;
          }
          loginUser(data.user);
          Promise.all([loadRentals(), loadSettings()]).catch(showRequestError);
          showToast("Welcome back, " + data.user.name + "!", "success");
        }).catch(function (error) {
          if (/campus ID verification|pending CTU Daanbantayan/i.test(error.message)) {
            verificationNotice.textContent = error.message;
            verificationNotice.classList.remove("hidden");
          }
          showRequestError(error);
        });
      });
    }

    if ($("forgotPasswordRequestForm")) {
      $("forgotPasswordRequestForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var button = $("forgotPasswordRequestForm").querySelector('[type="submit"]');
        button.disabled = true;
        button.textContent = "Sending...";
        apiRequest("password-reset-request", {
          method: "POST",
          body: { studentId: $("forgotStudentId").value.trim() }
        }).then(function (data) {
          $("forgotPasswordRequestForm").classList.add("hidden");
          $("forgotPasswordVerifyForm").classList.remove("hidden");
          $("forgotPasswordStatus").textContent = data.message;
          $("forgotPasswordCode").focus();
        }, showRequestError).then(function () {
          button.disabled = false;
          button.textContent = "Send Verification Code";
        });
      });
    }

    if ($("forgotPasswordVerifyForm")) {
      $("forgotPasswordVerifyForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var button = $("forgotPasswordVerifyForm").querySelector('[type="submit"]');
        button.disabled = true;
        button.textContent = "Verifying...";
        apiRequest("password-reset-verify", {
          method: "POST",
          body: {
            studentId: $("forgotStudentId").value.trim(),
            code: $("forgotPasswordCode").value.trim()
          }
        }).then(function (data) {
          $("forgotPasswordVerifyForm").classList.add("hidden");
          $("forgotPasswordResetForm").classList.remove("hidden");
          $("forgotPasswordStatus").textContent = data.message;
          $("forgotNewPassword").focus();
        }, showRequestError).then(function () {
          button.disabled = false;
          button.textContent = "Verify Code";
        });
      });
    }

    if ($("forgotPasswordResetForm")) {
      $("forgotPasswordResetForm").addEventListener("submit", function (e) {
        e.preventDefault();
        if ($("forgotNewPassword").value !== $("forgotConfirmPassword").value) {
          showToast("Passwords do not match.", "error");
          return;
        }
        var button = $("forgotPasswordResetForm").querySelector('[type="submit"]');
        button.disabled = true;
        button.textContent = "Saving...";
        apiRequest("password-reset-complete", {
          method: "POST",
          body: {
            password: $("forgotNewPassword").value,
            confirmPassword: $("forgotConfirmPassword").value
          }
        }).then(function (data) {
          hideModal("forgotPasswordModal");
          showModal("loginModal");
          $("loginEmail").value = $("forgotStudentId").value.trim();
          $("loginPass").value = "";
          showToast(data.message, "success");
        }, showRequestError).then(function () {
          button.disabled = false;
          button.textContent = "Save New Password";
        });
      });
    }

    if ($("registerForm")) {
      $("registerForm").addEventListener("submit", function (e) {
        e.preventDefault();
        if ($("regPass").value !== $("regConfirm").value) {
          showToast("Passwords do not match.", "error");
          return;
        }
        var campusIdPhoto = $("regCampusIdPhoto").files[0];
        if (!campusIdPhoto || !["image/jpeg", "image/png", "image/webp"].includes(campusIdPhoto.type) ||
            campusIdPhoto.size > 4 * 1024 * 1024) {
          showToast("Choose a JPEG, PNG, or WebP student ID image no larger than 4 MB.", "error");
          return;
        }
        var submitButton = $("registerForm").querySelector('[type="submit"]');
        submitButton.disabled = true;
        submitButton.textContent = "Submitting...";
        readFileAsDataUrl(campusIdPhoto).then(function (photoData) {
          return apiRequest("register", {
            method: "POST",
            body: {
              name: $("regName").value.trim(),
              studentId: $("regSid").value.trim(),
              email: $("regEmail").value.trim(),
              phone: $("regPhone").value.trim(),
              school: CAMPUS_NAME,
              program: $("regProgram").value.trim(),
              password: $("regPass").value,
              campusConfirmed: $("regCampusConfirmed").checked,
              termsAccepted: $("regTermsAccepted").checked,
              campusIdPhoto: photoData
            }
          });
        }).then(function (data) {
          hideModal("registerModal");
          showModal("loginModal");
          $("loginEmail").value = $("regSid").value.trim();
          $("loginPass").value = "";
          var verificationNotice = $("loginVerificationNotice");
          verificationNotice.textContent = data.message;
          verificationNotice.classList.remove("hidden");
          showToast(data.message, "success");
        }).catch(showRequestError).then(function () {
          submitButton.disabled = false;
          submitButton.textContent = "Create Student Account ➔";
        });
      });
    }

    if ($("profileForm")) {
      $("profileForm").addEventListener("submit", function (e) {
        e.preventDefault();
        apiRequest("profile", {
          method: "PATCH",
          body: {
            name: $("profileName").value.trim(),
            email: $("profileEmail").value.trim(),
            phone: $("profilePhone").value.trim(),
            school: CAMPUS_NAME,
            program: $("profileProgram").value.trim(),
            password: $("profilePassword").value
          }
        }).then(function (data) {
          applyUser(data.user);
          $("userNameSm").textContent = state.user.name;
          $("userAvatarSm").textContent = (state.user.name || "").split(" ").map(function (word) {
            return word[0];
          }).join("").slice(0, 2).toUpperCase();
          hideModal("profileModal");
          showToast("Profile settings saved.", "success");
        }).catch(showRequestError);
      });
    }

    if ($("adminPassForm")) {
      $("adminPassForm").addEventListener("submit", function (e) {
        e.preventDefault();
        apiRequest("admin-login", {
          method: "POST",
          body: {
            identity: $("adminEmailInput").value.trim(),
            password: $("adminPassInput").value
          }
        }).then(function (data) {
          hideModal("adminPassModal");
          applyUser(data.admin);
          state.loggedIn = true;
          state.user = data.admin;
          enterAdmin();
          showToast("Welcome to Administrator Suite, " + data.admin.name + "!", "success");
        }).catch(showRequestError);
      });
    }

    if ($("rentForm")) {
      $("rentForm").addEventListener("submit", function (e) {
        e.preventDefault();
        if (!handleRentSubmitAttempt(e)) {
          return;
        }

        var itemId = $("rentItemId").value;
        var item = null;
        for (var i = 0; i < state.inventory.length; i++) {
          if (state.inventory[i].id === itemId) { item = state.inventory[i]; break; }
        }
        if (!item) return;

        if (!state.loggedIn) {
          hideModal("rentModal");
          showModal("loginModal");
          showToast("Please log in to complete your rental.", "info");
          return;
        }

        var submitButton = $("btnSubmitRent") || document.querySelector("#rentForm button[type='submit']");
        if (submitButton) {
          submitButton.disabled = true;
          submitButton.classList.add("btn-disabled");
        }

        var days = parseInt($("rentDays").value, 10);
        var pickupTimeVal = $("rentPickupTime") ? $("rentPickupTime").value : "09:00 AM";
        apiRequest("rentals", {
          method: "POST",
          body: {
            itemId: item.id,
            startDate: $("rentStartDate").value,
            contactPhone: $("rentPhone").value.trim(),
            pickupStation: $("rentPickupStation").value,
            pickupTime: pickupTimeVal,
            returnTime: "05:00 PM",
            days: days,
            paymentMethod: $("rentPay").value
          }
        }).then(function () {
          hideModal("rentModal");
          showToast("Rental request recorded for " + item.name + ". It will be rejected automatically if not reviewed within 24 hours.", "success");
          if (submitButton) {
            submitButton.disabled = false;
            submitButton.classList.remove("btn-disabled");
          }
          return Promise.all([loadRentals(), loadInventory(), loadAdminOperations()]);
        }).catch(function (error) {
          showRequestError(error);
          loadRentals().catch(showRequestError);
          if (submitButton) {
            submitButton.disabled = false;
            submitButton.classList.remove("btn-disabled");
          }
          updateRentAvailability();
        });
      });
    }

    var submitRentBtn = $("btnSubmitRent") || document.querySelector("#rentForm button[type='submit']");
    if (submitRentBtn) {
      submitRentBtn.addEventListener("click", function (e) {
        if (!handleRentSubmitAttempt(e)) {
          e.preventDefault();
          e.stopPropagation();
        }
      });
    }

    var rentSubmitWrap = $("rentSubmitWrapper");
    if (rentSubmitWrap) {
      rentSubmitWrap.addEventListener("click", function (e) {
        if (!handleRentSubmitAttempt(e)) {
          e.preventDefault();
          e.stopPropagation();
        }
      });
    }

    if ($("inventoryItemForm")) {
      $("inventoryItemForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var categorySelect = $("inventoryItemCategory");
        var id = $("inventoryItemId").value;
        var payload = {
          name: $("inventoryItemName").value.trim(),
          category: categorySelect.value,
          catLabel: categorySelect.options[categorySelect.selectedIndex].textContent,
          condition: $("inventoryItemCondition").value,
          desc: $("inventoryItemDescription").value.trim(),
          specs: $("inventoryItemSpecs").value.split(/\r?\n/).map(function (spec) { return spec.trim(); }).filter(Boolean),
          dailyRate: Number($("inventoryItemRate").value),
          deposit: Number($("inventoryItemDeposit").value),
          total: Number($("inventoryItemStock").value)
        };
        var action = id ? "inventory-update&id=" + encodeURIComponent(id) : "inventory";
        apiRequest(action, { method: id ? "PUT" : "POST", body: payload }).then(function () {
          hideModal("inventoryItemModal");
          showToast("Inventory item saved.", "success");
          return loadInventory();
        }).catch(showRequestError);
      });
    }

    if ($("damageReportForm")) {
      $("damageReportForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var estimatedCost = $("damageEstimatedCost").value;
        apiRequest("damage-reports", {
          method: "POST",
          body: {
            rentalId: $("damageRentalId").value,
            type: $("damageType").value,
            description: $("damageDescription").value.trim(),
            estimatedCost: estimatedCost === "" ? null : Number(estimatedCost)
          }
        }).then(function () {
          hideModal("damageReportModal");
          showToast("Damage/loss report submitted for staff review.", "success");
          var reloads = [loadRentals()];
          if (state.adminMode) reloads.push(loadDamageReports());
          return Promise.all(reloads);
        }).catch(showRequestError);
      });
    }

    if ($("paymentType")) {
      $("paymentType").addEventListener("change", updatePaymentRentalOptions);
    }

    if ($("paymentForm")) {
      $("paymentForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var saveButton = $("paymentForm").querySelector("button[type='submit']");
        saveButton.disabled = true;
        apiRequest("payments", {
          method: "POST",
          body: {
            rentalId: $("paymentRentalId").value,
            type: $("paymentType").value,
            amount: Number($("paymentAmount").value),
            method: $("paymentMethod").value,
            reference: $("paymentReference").value.trim()
          }
        }).then(function () {
          hideModal("paymentModal");
          showToast("Payment record saved.", "success");
          return Promise.all([loadAdminOperations(), loadDamageReports()]);
        }).catch(function (error) {
          showRequestError(error);
        }).then(function () {
          saveButton.disabled = false;
        });
      });
    }

    if ($("rentalPaymentForm")) {
      $("rentalPaymentForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var saveButton = $("rentalPaymentForm").querySelector("button[type='submit']");
        saveButton.disabled = true;
        apiRequest("rental-payment-bundle", {
          method: "POST",
          body: {
            rentalId: $("rentalPaymentId").value,
            method: $("rentalPaymentMethod").value,
            reference: $("rentalPaymentReference").value.trim(),
            receivedConfirmed: $("rentalPaymentConfirmed").checked
          }
        }).then(function (data) {
          hideModal("rentalPaymentModal");
          showToast("Recorded rental fee ₱" + Number(data.rentalFeeAmount).toFixed(2) +
            " and security deposit ₱" + Number(data.depositAmount).toFixed(2) +
            " for LN-" + data.rentalId + ".", "success");
          return loadAdminOperations();
        }).catch(showRequestError).then(function () {
          saveButton.disabled = false;
        });
      });
    }

    if ($("rentDays")) {
      ["input", "change", "blur", "keyup"].forEach(function (evtName) {
        $("rentDays").addEventListener(evtName, function () {
          var itemId = $("rentItemId").value;
          var item = null;
          for (var i = 0; i < state.inventory.length; i++) {
            if (state.inventory[i].id === itemId) { item = state.inventory[i]; break; }
          }
          checkDurationLimit();
          if (item) updateRentCost(item);
          updateRentAvailability();
        });
      });
    }

    if ($("rentStartDate")) {
      $("rentStartDate").addEventListener("change", function () {
        syncPickupSlots();
        var item = state.inventory.find(function (inventoryItem) {
          return inventoryItem.id === $("rentItemId").value;
        });
        checkDurationLimit();
        if (item) updateRentCost(item);
        updateRentAvailability();
      });
    }

    if ($("rentPickupTime")) {
      $("rentPickupTime").addEventListener("change", function () {
        var item = state.inventory.find(function (inventoryItem) {
          return inventoryItem.id === $("rentItemId").value;
        });
        if (item) updateRentCost(item);
      });
    }

    if ($("catalogSearch")) {
      $("catalogSearch").addEventListener("input", function () {
        var activeChip = document.querySelector("#catalogCatChips .chip.active");
        var cat = activeChip ? activeChip.getAttribute("data-ccat") : "all";
        renderCatalog("catalogGrid", cat, this.value);
      });
    }

    if ($("browseSearch")) {
      $("browseSearch").addEventListener("input", function () {
        var activeChip = document.querySelector("#browseCatChips .chip.active");
        var cat = activeChip ? activeChip.getAttribute("data-bcat") : "all";
        renderCatalog("browseGrid", cat, this.value);
      });
    }

    if ($("markReturnForm")) {
      $("markReturnForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = $("mrRentalId").value;
        var condition = $("mrCondition").value;
        var notes = $("mrNotes").value.trim();
        apiRequest("rental-return", {
          method: "PATCH",
          body: {
            id: id,
            returnStation: $("mrReturnStation").value,
            condition: condition,
            notes: notes
          }
        })
          .then(function () {
            hideModal("returnModal");
            showToast("Equipment return recorded (Condition: " + condition + ").", "success");
            return Promise.all([
              loadRentals(),
              loadInventory(),
              loadAdminUsers(),
              loadAdminOperations(),
              loadDamageReports()
            ]);
          }).catch(showRequestError);
      });
    }

    if ($("settingsForm")) {
      $("settingsForm").addEventListener("submit", function (e) {
        e.preventDefault();
        apiRequest("settings", {
          method: "PUT",
          body: {
            overdueRate: Number($("sOverdue").value),
            maxDuration: Number($("sMaxDays").value),
            depositPercent: Number($("sDepPct").value),
            hubOpenTime: $("sHubOpen") ? $("sHubOpen").value : "08:00 AM",
            hubCloseTime: $("sHubClose") ? $("sHubClose").value : "05:00 PM"
          }
        }).then(function () {
          showToast("System settings saved successfully.", "success");
          return loadSettings();
        }).catch(showRequestError);
      });
    }

    if ($("timeOverrideForm")) {
      $("timeOverrideForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = $("toRentalId").value;
        var pickupTime = $("toPickupTime") ? $("toPickupTime").value : "";
        var dueDate = $("toDueDate") ? $("toDueDate").value : "";
        var returnTime = $("toReturnTime") ? $("toReturnTime").value : "";
        apiRequest("rental-time-override", {
          method: "PATCH",
          body: {
            id: id,
            pickupTime: pickupTime,
            dueDate: dueDate,
            returnTime: returnTime
          }
        }).then(function () {
          hideModal("timeOverrideModal");
          showToast("Rental schedule updated successfully.", "success");
          return Promise.all([loadRentals(), loadAdminOperations()]);
        }).catch(showRequestError);
      });
    }

    if ($("customNotifForm")) {
      $("customNotifForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var submitBtn = $("customNotifForm").querySelector('button[type="submit"]');
        if (submitBtn && submitBtn.disabled) return;
        var recipient = $("notifTo").value.trim();
        var subject = $("notifSubj").value.trim();
        var message = $("notifMsg").value.trim();
        if (!subject || !message) {
          showToast("Please enter both a subject and message.", "error");
          return;
        }
        var originalLabel = submitBtn ? submitBtn.textContent : "";
        if (submitBtn) {
          submitBtn.disabled = true;
          submitBtn.textContent = "Sending...";
        }
        function restoreBtn() {
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = originalLabel;
          }
        }
        apiRequest("custom-notification", {
          method: "POST",
          body: {
            recipient: recipient || "ALL",
            subject: subject,
            message: message
          }
        }).then(function (data) {
          restoreBtn();
          $("customNotifForm").reset();
          showToast((data.message || "Custom notice dispatched.") + " Gmail: " +
            (data.email_configured ? data.emails_sent + " accepted" : "not configured"), "success");
        }).catch(function (err) {
          restoreBtn();
          showRequestError(err);
        });
      });
    }

    if ($("studentChatForm")) {
      $("studentChatForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var input = $("studentChatInput");
        var msg = input.value.trim();
        if (!msg) return;
        var btn = $("studentChatForm").querySelector("button[type='submit']");
        if (btn) btn.disabled = true;
        apiRequest("chat-messages", {
          method: "POST",
          body: { message: msg, as: "student" }
        }).then(function () {
          input.value = "";
          return loadStudentChat();
        }).catch(showRequestError).finally(function () {
          if (btn) btn.disabled = false;
        });
      });
    }

    if ($("adminChatForm")) {
      $("adminChatForm").addEventListener("submit", function (e) {
        e.preventDefault();
        if (!state.adminChatUserId) {
          showToast("Select a student conversation first.", "error");
          return;
        }
        var input = $("adminChatInput");
        var msg = input.value.trim();
        if (!msg) return;
        var btn = $("adminChatForm").querySelector("button[type='submit']");
        if (btn) btn.disabled = true;
        apiRequest("chat-messages", {
          method: "POST",
          body: { userId: state.adminChatUserId, message: msg }
        }).then(function () {
          input.value = "";
          return loadAdminChat(state.adminChatUserId);
        }).catch(showRequestError).finally(function () {
          if (btn) btn.disabled = false;
        });
      });
    }

    window.setInterval(function () {
      var chatWidget = $("studentChatWidget");
      if (state.loggedIn && !state.adminMode && chatWidget && !chatWidget.classList.contains("hidden")) {
        loadStudentChat().catch(function () {});
      } else if (state.adminMode && state.currentAdminView === "admin-help") {
        loadAdminChat(state.adminChatUserId).catch(function () {});
      }
    }, 6000);

    if ($("helpTicketForm")) {
      $("helpTicketForm").addEventListener("submit", function (e) {
        e.preventDefault();
        apiRequest("support", {
          method: "POST",
          body: {
            subject: $("helpSubject").value.trim(),
            message: $("helpMessage").value.trim()
          }
        }).then(function () {
          $("helpTicketForm").reset();
          showToast("Help request sent to the administrator.", "success");
          return loadHelpCenter();
        }).catch(showRequestError);
      });
    }

    if ($("usedListingType")) {
      $("usedListingType").addEventListener("change", updateListingTypeFields);
      updateListingTypeFields();
    }

    if ($("usedListingForm")) {
      $("usedListingForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var listingType = $("usedListingType").value;
        if (e.submitter && e.submitter.id === "btnRentalProviderApply") {
          var imageFile = $("providerStudentIdPhoto").files[0];
          var confirmations = [
            $("providerEnrollmentConfirmed").checked,
            $("providerEmailConfirmed").checked,
            $("providerTermsAccepted").checked,
            $("providerRentalPolicyAccepted").checked,
            $("providerDepositPolicyAccepted").checked
          ];
          if (!imageFile || imageFile.size > 4 * 1024 * 1024 ||
              !["image/jpeg", "image/png", "image/webp"].includes(imageFile.type)) {
            showToast("Choose a JPEG, PNG, or WebP student ID image no larger than 4 MB.", "error");
            return;
          }
          if (!confirmations.every(Boolean) || !$("providerYearLevel").value.trim() ||
              ($("providerFullName") && !$("providerFullName").value.trim()) ||
              ($("providerStudentId") && !$("providerStudentId").value.trim()) ||
              ($("providerSection") && !$("providerSection").value.trim())) {
            showToast("Fill in your full name, school ID, year, section, and confirm every requirement.", "error");
            return;
          }
          var reader = new FileReader();
          reader.onerror = function () {
            showToast("The student ID image could not be read. Choose it again and retry.", "error");
          };
          reader.onload = function () {
            apiRequest("rental-provider-applications", {
              method: "POST",
              body: {
                fullName: $("providerFullName") ? $("providerFullName").value.trim() : "",
                studentIdNumber: $("providerStudentId") ? $("providerStudentId").value.trim() : "",
                yearLevel: $("providerYearLevel").value.trim(),
                section: $("providerSection") ? $("providerSection").value.trim() : "",
                studentIdPhoto: reader.result,
                enrollmentConfirmed: confirmations[0],
                emailConfirmed: confirmations[1],
                termsAccepted: confirmations[2],
                rentalPolicyAccepted: confirmations[3],
                depositPolicyAccepted: confirmations[4]
              }
            }).then(function () {
              $("providerStudentIdPhoto").value = "";
              showToast("Application submitted. Admin Portal access is available only after approval.", "success");
              return loadHelpCenter();
            }).catch(showRequestError);
          };
          reader.readAsDataURL(imageFile);
          return;
        }
        if (listingType === "rent" && (!state.rentalProviderApplication ||
            state.rentalProviderApplication.status !== "approved")) {
          showToast("Apply and wait for rental-provider approval before submitting a rental item.", "error");
          return;
        }
        if (listingType === "sale" && $("usedItemMeetupDate") && $("usedItemMeetupDate").value &&
            $("usedItemMeetupDate").value < todayPhilippines()) {
          showToast("Pickup date cannot be in the past (Philippine time).", "error");
          return;
        }
        apiRequest("used-listings", {
          method: "POST",
          body: {
            listingType: listingType,
            title: $("usedItemTitle").value.trim(),
            description: $("usedItemDescription").value.trim(),
            askingPrice: listingType === "sale" ? Number($("usedItemPrice").value) : null,
            category: listingType === "rent" ? $("usedItemCategory").value : null,
            dailyRate: listingType === "rent" ? Number($("usedItemRate").value) : null,
            deposit: listingType === "rent" ? Number($("usedItemDeposit").value) : null,
            total: listingType === "rent" ? Number($("usedItemStock").value) : null,
            condition: listingType === "rent"
              ? $("usedItemRentalCondition").value : $("usedItemCondition").value,
            meetupLocation: listingType === "sale" && $("usedItemMeetupLocation")
              ? $("usedItemMeetupLocation").value.trim() : "",
            meetupDate: listingType === "sale" && $("usedItemMeetupDate")
              ? $("usedItemMeetupDate").value : "",
            meetupTime: listingType === "sale" && $("usedItemMeetupTime")
              ? $("usedItemMeetupTime").value : "",
            contactPhone: listingType === "sale" && $("usedItemContactPhone")
              ? $("usedItemContactPhone").value.trim() : "",
            contactConsent: listingType === "sale" && $("usedItemContactConsent").checked
          }
        }).then(function () {
          $("usedListingForm").reset();
          $("usedListingType").value = "sale";
          updateListingTypeFields();
          showToast("Item submitted for administrator review.", "success");
          return loadHelpCenter();
        }).catch(showRequestError);
      });
    }

    var navLogoIconEl = $("navLogoIcon");
    if (navLogoIconEl) {
      navLogoIconEl.addEventListener("click", function (e) {
        e.preventDefault();
        e.stopPropagation();
        showModal("adminPassModal");
      });
    }

    function checkAdminHash() {
      if (window.location.hash === "#admin" || window.location.hash === "#/admin" || window.location.hash === "#admin-portal") {
        showModal("adminPassModal");
      }
    }
    checkAdminHash();
    window.addEventListener("hashchange", checkAdminHash);
    document.addEventListener("visibilitychange", function () {
      if (!document.hidden && state.loggedIn && !state.adminMode) {
        loadRentals().catch(showRequestError);
      }
    });

    document.addEventListener("keydown", function (e) {
      if (
        (e.altKey && (e.key === "a" || e.key === "A")) ||
        (e.ctrlKey && e.altKey && (e.key === "a" || e.key === "A")) ||
        ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === "A" || e.key === "a"))
      ) {
        if (e.preventDefault) e.preventDefault();
        showModal("adminPassModal");
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
