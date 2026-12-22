/**
 * Cargo — admin UI behaviour.
 * Tabs, toggle switches, live URL preview, AJAX save/test, and the client
 * for the server-side bulk jobs (start/pause/resume/cancel + polling).
 */
(($) => {
  "use strict";

  const cfg = window.isxsAdmin || {};
  const i18n = cfg.i18n || {};

  // Fill %s / %d / %1$s placeholders in a translated string from cfg.i18n.
  const fmt = (text, ...args) => {
    let next = 0;
    return String(text).replace(/%(\d+\$)?[sd]/g, (m, pos) =>
      String(pos ? args[parseInt(pos, 10) - 1] : args[next++]),
    );
  };
  const connections = cfg.connections || {};
  const providerLogos = cfg.providerLogos || {};

  /* ------------------------------------------------------------------
   * Storage/Migrate tab provider pickers — these only pick which already-
   * configured connection (from the Connections tab) to use as the
   * destination/source; they no longer hold their own endpoint/bucket/key
   * fields. The destination picker exists twice (Storage tab, and the
   * "To" column on the Migrate tab) and is kept in sync in both places.
   * ---------------------------------------------------------------- */

  const badgeStateFor = (slug) => {
    const c = connections[slug];
    if (!c || !c.configured) {
      return {
        state: "unknown",
        text: i18n.connNotConfigured,
      };
    }
    if (c.status === "ok") {
      return { state: "ok", text: i18n.connOk };
    }
    if (c.status === "error") {
      return { state: "error", text: c.statusMessage || i18n.connFailed };
    }
    return { state: "unknown", text: i18n.connUntested };
  };

  const renderConnBadge = ($badge, slug) => {
    const b = badgeStateFor(slug);
    $badge.attr("data-state", b.state).find("span").last().text(b.text);
  };

  // Live-update the Storage/Delivery card heads (logo, provider label and
  // bucket/region) plus the picker trigger whenever the destination
  // provider changes — no page reload needed.
  const renderProviderHeads = (slug) => {
    const c = connections[slug] || {};
    const label = c.label || slug;
    const logo = providerLogos[slug] || "";

    const $sLogo = $("#isxs-storage-head-logo");
    const $sSub = $("#isxs-storage-head-sub");
    if ($sLogo.length) $sLogo.html(logo);
    if ($sSub.length) {
      let t = label;
      if (c.bucket) t += ` · ${c.bucket}`;
      if (c.region) t += ` · ${c.region}`;
      $sSub.text(t);
    }

    const $dLogo = $("#isxs-delivery-head-logo");
    const $dSub = $("#isxs-delivery-head-sub");
    if ($dLogo.length) $dLogo.html(logo);
    if ($dSub.length) {
      $dSub.text(c.bucket ? `${label} · ${c.bucket}` : fmt(i18n.noBucket, label));
    }

    $("#isxs-dest-provider-selected-logo").html(logo);
    $("#isxs-dest-provider-selected-label").text(label);

    $("#isxs-dest-provider-menu .isxs-picker-option")
      .removeClass("is-selected")
      .attr("aria-selected", "false")
      .filter(`[data-provider="${slug}"]`)
      .addClass("is-selected")
      .attr("aria-selected", "true");
  };

  const selectDestinationProvider = (slug) => {
    $("#isxs-provider, #isxs-provider-migrate-mirror").val(slug);
    $(".isxs-provider-card, .isxs-dest-provider-card")
      .removeClass("is-active")
      .filter(`[data-provider="${slug}"]`)
      .addClass("is-active");
    renderProviderHeads(slug);
    renderConnBadge($("#isxs-dest-status-badge"), slug);
    updateUrlPreview();
    saveSettingsDebounced();
  };

  const selectSourceProvider = (slug) => {
    $("#isxs-source-provider").val(slug);
    $(".isxs-source-provider-card")
      .removeClass("is-active")
      .filter(`[data-provider="${slug}"]`)
      .addClass("is-active");
    saveSettingsDebounced();
  };

  $(".isxs-provider-card, .isxs-dest-provider-card").on("click", (e) => {
    selectDestinationProvider($(e.currentTarget).data("provider"));
  });
  $(".isxs-source-provider-card").on("click", (e) => {
    selectSourceProvider($(e.currentTarget).data("provider"));
  });

  // Storage/Migrate tab pickers only allow selecting a provider that's
  // actually verified (status 'ok') — this was previously computed only
  // at page load (PHP), so a fresh save+test on the Connections tab
  // never unlocked its picker cards without a hard refresh. Called after
  // every Connections-tab save to keep them in sync live.
  const updateProviderPickerState = (slug, verified) => {
    $(
      `.isxs-provider-card[data-provider="${slug}"], .isxs-source-provider-card[data-provider="${slug}"], .isxs-dest-provider-card[data-provider="${slug}"]`,
    )
      .prop("disabled", !verified)
      .toggleClass("is-unconfigured", !verified);
    // Keep the Storage-card picker's options in sync — a provider that
    // isn't verified yet can't be picked as the destination there either.
    $(`#isxs-dest-provider-menu .isxs-picker-option[data-provider="${slug}"]`)
      .toggleClass("is-disabled", !verified)
      .attr("aria-disabled", verified ? "false" : "true");
  };

  /* ------------------------------------------------------------------
   * Tabs
   * ---------------------------------------------------------------- */

  const switchTab = (tab) => {
    $(".isxs-nav-item").removeClass("is-active");
    $(`.isxs-nav-item[data-tab="${tab}"]`).addClass("is-active");
    $(".isxs-tab").removeClass("is-active");
    $(`[data-tab-panel="${tab}"]`).addClass("is-active");
  };

  $(".isxs-nav-item").on("click", (e) => {
    switchTab($(e.currentTarget).data("tab"));
  });

  /* ------------------------------------------------------------------
   * Toggle switches
   * ---------------------------------------------------------------- */

  const isOn = (setting) =>
    $('.isxs-switch[data-setting="' + setting + '"]')
      .first()
      .hasClass("is-on");

  $(".isxs-switch").on("click", (e) => {
    const $btn = $(e.currentTarget);
    // Switches without a data-setting are not settings toggles — nothing
    // to auto-save (defensive: any future non-settings switches go through
    // their own handler).
    if (!$btn.attr("data-setting")) {
      return;
    }
    $btn
      .toggleClass("is-on")
      .attr("aria-checked", $btn.hasClass("is-on") ? "true" : "false");
    syncConditionalFields();
    updateUrlPreview();
    // Connection-card toggles (path_style/send_public_acl) save via
    // their own card's "Save" button instead — only the Storage/
    // Migrate tab toggles auto-save here.
    if (!$btn.closest(".isxs-connection-card").length) {
      saveSettingsDebounced();
    }
  });

  // Fields that only apply while their own toggle is on — hidden rather
  // than disabled, so an off feature does not look like a setting you
  // forgot to fill in.
  const syncConditionalFields = () => {
    $("#isxs-prefix-field").toggle(isOn("use_prefix"));
    $("#isxs-optimize-fields").toggle(isOn("optimize_images"));
    $("#isxs-typefolder-fields").toggle(isOn("use_type_folder"));
    // Year/month and version are skipped server-side once a file lands in a
    // content folder, so show them as inert rather than leaving two toggles
    // that look on but no longer do anything.
    const flattened = isOn("use_type_folder");
    $('.isxs-switch[data-setting="use_year_month"], .isxs-switch[data-setting="use_object_version"]')
      .closest(".isxs-toggle")
      .toggleClass("is-superseded", flattened);
  };

  /* ------------------------------------------------------------------
   * Live URL preview
   * ---------------------------------------------------------------- */

  const currentDomain = () => {
    const cdn = $.trim($("#isxs-cdn-domain").val());
    if (cdn) {
      return cdn.replace(/^https?:\/\//, "").replace(/\/+$/, "");
    }

    const c = connections[$("#isxs-provider").val()] || {};
    const bucket = c.bucket || "my-bucket";
    const endpoint = c.endpoint || "";
    if (endpoint) {
      const host = endpoint.replace(/^https?:\/\//, "").replace(/\/+$/, "");
      return c.pathStyle ? host + "/" + bucket : bucket + "." + host;
    }
    const region = c.region || "us-east-1";
    return bucket + ".s3." + region + ".amazonaws.com";
  };

  // Preview one representative content type — a product image, since that
  // is the case most people are configuring for.
  const typeFolderSample = () => {
    const folder = $.trim($("#isxs-product-folder").val()) || "products";
    return folder + "/" + i18n.sampleProduct + "/";
  };

  const updateUrlPreview = () => {
    const now = new Date();
    const ym = now.getFullYear() + "/" + ("0" + (now.getMonth() + 1)).slice(-2);
    const prefix = $.trim($("#isxs-prefix").val()) || "wp-content/uploads/";

    $("[data-url-preview]").each((index, el) => {
      const $p = $(el);

      const part = (name, value, on) => {
        const $el = $p.find(`[data-part="${name}"]`);
        $el.toggleClass("is-off", !on);
        $el.find("code").text(on ? value : "—");
      };

      part("scheme", isOn("force_https") ? "https://" : "http://", true);
      part("domain", currentDomain(), true);
      const flattened = isOn("use_type_folder");
      part("prefix", prefix, isOn("use_prefix"));
      part("typefolder", typeFolderSample(), flattened);
      part("yearmonth", ym + "/", isOn("use_year_month") && !flattened);
      part("version", "48291736/", isOn("use_object_version") && !flattened);
    });

    // Assets preview (Assets tab) — CDN domain fronts the site, so only
    // scheme/domain/path apply; the path stays the theme/plugin file.
    const $asset = $('[data-url-preview="assets"]');
    if ($asset.length) {
      const assetDomain = $.trim($("#isxs-assets-cdn-domain").val());
      const mediaDomain = $.trim($("#isxs-cdn-domain").val());
      const domain = (assetDomain || mediaDomain)
        .replace(/^https?:\/\//, "")
        .replace(/\/+$/, "");
      const on = isOn("assets_enabled") && !!domain;
      const apart = (name, value, active) => {
        const $el = $asset.find(`[data-part="${name}"]`);
        $el.toggleClass("is-off", !active);
        $el.find("code").text(active ? value : "—");
      };
      apart("ascheme", isOn("assets_force_https") ? "https://" : "http://", true);
      apart("adomain", domain || "cdn.example.com", on);
      apart("apath", "wp-content/themes/" + i18n.sampleTheme + "/style.css", on);
    }
  };

  $("#isxs-prefix, #isxs-cdn-domain, #isxs-assets-cdn-domain, #isxs-product-folder").on(
    "input",
    updateUrlPreview,
  );
  // 'change' (fires on blur/Enter, not per keystroke) auto-saves these —
  // 'input' above only drives the live preview.
  $(
    "#isxs-prefix, #isxs-cdn-domain, #isxs-assets-cdn-domain, #isxs-source-folders, #isxs-offload-folders, #isxs-source-public-url, [data-folder-field], #isxs-pdf-folders, #isxs-pdf-backup, #isxs-pdf-dpi, #isxs-optimize-max, #isxs-optimize-product-max",
  ).on("change", () => {
    saveSettingsDebounced();
  });

  /* ------------------------------------------------------------------
   * Secret key masking — show a decoy value (so the field visibly looks
   * filled in) instead of the real secret or a blank box. The real value
   * never touches the DOM; typing replaces the decoy, leaving it alone
   * keeps whatever was last saved.
   * ---------------------------------------------------------------- */

  const SECRET_MASK = "•".repeat(16);
  const $secretFields = $(".isxs-conn-secret-key");

  const maskSecretField = ($el, hasSecret) => {
    $el.data("has-secret", !!hasSecret);
    if (hasSecret) {
      $el.val(SECRET_MASK).data("masked", true);
    } else {
      $el.val("").data("masked", false);
    }
  };

  const secretValueToSubmit = ($el) => ($el.data("masked") ? "" : $el.val());

  $secretFields.each((index, el) => {
    const $el = $(el);
    maskSecretField($el, $el.attr("data-has-secret") === "1");
  });

  $secretFields
    .on("focus", (e) => {
      const $el = $(e.currentTarget);
      if ($el.data("masked")) {
        $el.val("").data("masked", false);
      }
    })
    .on("blur", (e) => {
      const $el = $(e.currentTarget);
      if ($.trim($el.val()) === "" && $el.data("has-secret")) {
        $el.val(SECRET_MASK).data("masked", true);
      }
    });

  /* ------------------------------------------------------------------
   * Save settings
   * ---------------------------------------------------------------- */

  const collectSettings = () => {
    const data = {
      action: "isxs_save_settings",
      nonce: cfg.nonce,
      provider: $("#isxs-provider").val(),
      prefix: $.trim($("#isxs-prefix").val()),
      cdn_domain: $.trim($("#isxs-cdn-domain").val()),
      assets_cdn_domain: $.trim($("#isxs-assets-cdn-domain").val()),
      source_provider: $("#isxs-source-provider").val(),
      source_folders: $.trim($("#isxs-source-folders").val()),
      offload_folders: $.trim($("#isxs-offload-folders").val()),
      pdf_folders: $.trim($("#isxs-pdf-folders").val()),
      pdf_backup: $.trim($("#isxs-pdf-backup").val()),
      pdf_dpi: $("#isxs-pdf-dpi").val(),
      optimize_max_dimension: $("#isxs-optimize-max").val(),
      optimize_product_max: $("#isxs-optimize-product-max").val(),
      source_public_base_url: $.trim($("#isxs-source-public-url").val()),
    };
    // Connection-card toggles (path_style/send_public_acl) are scoped
    // per provider card and saved via isxs_save_connection instead —
    // exclude them here so this settings-only save doesn't submit
    // whichever card's toggle happens to match by data-setting name.
    $(".isxs-switch")
      .not(".isxs-connection-card .isxs-switch")
      .each((index, el) => {
        const key = $(el).data("setting");
        if (!(key in data)) {
          data[key] = $(el).hasClass("is-on") ? 1 : 0;
        }
      });
    // Folder names are read off the markup rather than listed here, so
    // adding a content type stays a one-place change in PHP.
    $("[data-folder-field]").each((index, el) => {
      const $el = $(el);
      data[$el.data("folder-field")] = $.trim($el.val());
    });
    return data;
  };

  /* ------------------------------------------------------------------
   * Toast — small transient feedback for auto-saves (no more manual
   * save button/bar to show inline status in).
   * ---------------------------------------------------------------- */

  let toastTimer = null;
  const showToast = (text, isError) => {
    const $toast = $("#isxs-toast");
    clearTimeout(toastTimer);
    $toast.text(text).toggleClass("is-error", !!isError).addClass("is-visible");
    toastTimer = setTimeout(() => {
      $toast.removeClass("is-visible");
    }, 2500);
  };

  const saveSettings = () => {
    showToast(cfg.i18n.saving, false);

    $.post(cfg.ajaxUrl, collectSettings())
      .done((res) => {
        if (res && res.success) {
          // Every response carries a fresh nonce — swap it in so a page
          // left open past the nonce lifetime keeps saving instead of
          // failing with an unexplained error.
          if (res.data.nonce) {
            cfg.nonce = res.data.nonce;
          }
          showToast(res.data.message, !!res.data.warning);
          if (typeof res.data.source_prefix !== "undefined") {
            cfg.sourceMedia = res.data.source_prefix;
            $("#isxs-source-folders").trigger("isxs:media");
          }
          $secretFields.each((index, el) => {
            const $el = $(el);
            const willHaveSecret =
              $el.data("masked") || $.trim($el.val()) !== "";
            maskSecretField($el, willHaveSecret);
          });
          if (res.data.destination_changed) {
            // The destination provider just switched — every
            // tool's resume state pointed at the previous one,
            // and the ring/counts shown were computed against it too.
            resetToolsUI();
          }
        } else {
          showToast(
            (res && res.data && res.data.message) || cfg.i18n.error,
            true,
          );
        }
      })
      .fail((xhr) => {
        showToast(
          xhr && (xhr.status === 403 || xhr.status === 401)
            ? cfg.i18n.sessionExpired
            : cfg.i18n.error,
          true,
        );
      });
  };

  // Coalesces rapid changes (e.g. flipping two toggles back to back)
  // into one request — each save always sends the full current snapshot,
  // so debouncing is purely a request-count optimization.
  let saveSettingsTimer = null;
  const saveSettingsDebounced = () => {
    clearTimeout(saveSettingsTimer);
    saveSettingsTimer = setTimeout(saveSettings, 300);
  };

  /* ------------------------------------------------------------------
   * Connections tab — one card per provider, save + test in one click.
   * ---------------------------------------------------------------- */

  $(".isxs-conn-save-btn").on("click", (e) => {
    const $btn = $(e.currentTarget);
    const $card = $btn.closest(".isxs-connection-card");
    const slug = $card.data("provider");
    const $badge = $card.find("[data-conn-badge]");
    const $secret = $card.find(".isxs-conn-secret-key");

    $btn.prop("disabled", true).text(cfg.i18n.saving);

    const data = {
      action: "isxs_save_connection",
      nonce: cfg.nonce,
      provider: slug,
      endpoint: $.trim($card.find(".isxs-conn-endpoint").val()),
      region: $.trim($card.find(".isxs-conn-region").val()),
      bucket: $.trim($card.find(".isxs-conn-bucket").val()),
      access_key: $.trim($card.find(".isxs-conn-access-key").val()),
      secret_key: secretValueToSubmit($secret),
      path_style: $card
        .find('.isxs-switch[data-setting="path_style"]')
        .hasClass("is-on")
        ? 1
        : 0,
      send_public_acl: $card
        .find('.isxs-switch[data-setting="send_public_acl"]')
        .hasClass("is-on")
        ? 1
        : 0,
    };

    $.post(cfg.ajaxUrl, data)
      .done((res) => {
        if (res && res.success) {
          if (res.data.nonce) {
            cfg.nonce = res.data.nonce;
          }
          const willHaveSecret =
            $secret.data("masked") || $.trim($secret.val()) !== "";
          maskSecretField($secret, willHaveSecret);

          connections[slug] = connections[slug] || {};
          connections[slug].endpoint = data.endpoint;
          connections[slug].region = data.region;
          connections[slug].bucket = data.bucket;
          connections[slug].pathStyle = !!data.path_style;
          connections[slug].configured = res.data.configured;
          connections[slug].status = res.data.connected
            ? "ok"
            : res.data.configured
              ? "error"
              : "unknown";
          connections[slug].statusMessage = res.data.message;

          $card
            .find(".isxs-conn-disconnect-btn")
            .prop("hidden", !willHaveSecret && data.access_key === "");
          renderConnBadge($badge, slug);
          $card.toggleClass("is-unconfigured", !res.data.configured);
          updateProviderPickerState(slug, !!res.data.connected);

          if (res.data.affects_destination) {
            renderConnBadge($("#isxs-dest-status-badge"), slug);
            updateUrlPreview();
          }
          if (res.data.affects_destination || res.data.affects_source) {
            resetToolsUI();
          }
        } else {
          // No badge state fits "we tried to save and it broke" — the
          // top badge is reserved for real destination reachability,
          // so a request-level failure surfaces on the message text
          // only, not by faking a connection state.
          $badge
            .attr("data-state", "error")
            .find("span")
            .last()
            .text((res && res.data && res.data.message) || cfg.i18n.error);
        }
      })
      .fail((xhr) => {
        // A 403 here is a lapsed nonce or a session that was logged out
        // elsewhere, not a bucket problem — saying "Connection failed"
        // sent people hunting through their storage credentials for a
        // fault that was only ever in this tab.
        const expired = xhr && (xhr.status === 403 || xhr.status === 401);
        $badge
          .attr("data-state", "error")
          .find("span")
          .last()
          .text(expired ? cfg.i18n.sessionExpired : cfg.i18n.error);
        if (expired) {
          showToast(cfg.i18n.sessionExpired, true);
        }
      })
      .always(() => {
        $btn.prop("disabled", false).text(cfg.i18n.connSave);
      });
  });

  // Forget one provider's keys and blank its card. The server keeps the
  // endpoint/region/bucket out of sight: media URLs are built from them.
  $(".isxs-conn-disconnect-btn").on("click", async (e) => {
    const $btn = $(e.currentTarget);
    const $card = $btn.closest(".isxs-connection-card");
    const slug = $card.data("provider");
    const label = (connections[slug] && connections[slug].label) || slug;
    if (
      !(await confirmModal({
        title: fmt(i18n.disconnectTitle, label),
        text: i18n.disconnectBody,
      }))
    ) {
      return;
    }

    const $buttons = $card.find(".isxs-card-foot .isxs-btn");
    $buttons.prop("disabled", true);
    $.post(cfg.ajaxUrl, {
      action: "isxs_disconnect",
      nonce: cfg.nonce,
      provider: slug,
    })
      .done((res) => {
        if (!res || !res.success) {
          showToast((res && res.data && res.data.message) || i18n.error, true);
          return;
        }
        cfg.nonce = res.data.nonce;
        const form = res.data.form;
        $card.find(".isxs-conn-endpoint").val(form.endpoint);
        $card.find(".isxs-conn-region").val(form.region);
        $card.find(".isxs-conn-bucket").val(form.bucket);
        $card.find(".isxs-conn-access-key").val("");
        ["path_style", "send_public_acl"].forEach((key) => {
          $card
            .find(`.isxs-switch[data-setting="${key}"]`)
            .toggleClass("is-on", !!form[key])
            .attr("aria-checked", form[key] ? "true" : "false");
        });
        maskSecretField($card.find(".isxs-conn-secret-key"), false);
        $btn.prop("hidden", true);

        connections[slug] = Object.assign(connections[slug] || {}, {
          configured: false,
          status: "unknown",
          statusMessage: "",
        });
        renderConnBadge($card.find("[data-conn-badge]"), slug);
        $card.addClass("is-unconfigured");
        updateProviderPickerState(slug, false);
        if ($("#isxs-provider").val() === slug) {
          renderConnBadge($("#isxs-dest-status-badge"), slug);
        }
        resetToolsUI();
        showToast(res.data.message);
      })
      .fail((xhr) => {
        const expired = xhr && (xhr.status === 403 || xhr.status === 401);
        showToast(expired ? i18n.sessionExpired : i18n.error, true);
      })
      .always(() => {
        $buttons.prop("disabled", false);
      });
  });

  /* ------------------------------------------------------------------
   * Stats helpers
   * ---------------------------------------------------------------- */

  // Offload Status panel foot: every source counted — the Media Library
  // plus each "Upload server folders" folder. Called from both renderers,
  // since a poll repaints the folder rows before the stats.
  let lastServerRows = [];
  let lastStats = cfg.stats || {};
  const renderStatusFoot = () => {
    const stats = lastStats;
    let total = stats.total || 0;
    let onBucket = stats.in_bucket || 0;
    lastServerRows.forEach((r) => {
      total += r.offloaded + r.remaining;
      onBucket += r.offloaded;
    });
    $("#isxs-status-total").text(total.toLocaleString());
    $("#isxs-status-onbucket").text(onBucket.toLocaleString());
    // One Offload run covers every source, so its button counts them all.
    $("#isxs-status-remaining-num").text(Math.max(total - onBucket, 0).toLocaleString());
  };

  const applyStats = (stats) => {
    if (!stats) {
      return;
    }
    // Bucket-aware: reflects progress toward the CURRENTLY configured
    // destination bucket (the same rule as the tools' denominators — see
    // ISXM_Tools::tool_total()), not a lifetime total across every
    // bucket ever used. `in_bucket` counts every attachment physically
    // on that destination (including files that arrived via Migrate) —
    // that's the honest "how much is really on the cloud" number;
    // `offloaded` would undercount migrated files.
    const onBucket = stats.in_bucket || 0;
    const total = stats.total || 0;
    const percent = total > 0 ? Math.floor((onBucket / total) * 100) : 0;
    $("#isxs-ring").css("--pct", percent);
    $("#isxs-ring-label").text(percent + "%");
    $("#isxs-stat-offloaded").text(onBucket.toLocaleString());
    $("#isxs-stat-total").text(total.toLocaleString());

    // Offload Status widget in the header — same numbers, compact.
    $("#isxs-status-percent").text(percent + "%");
    $("#isxs-status-fill").css("width", percent + "%");
    $("#isxs-status-offloaded").text(onBucket.toLocaleString());
    lastStats = stats;
    renderStatusFoot();
    const statusRemaining = Math.max(total - onBucket, 0);
    $("#isxs-status-remaining").text(statusRemaining.toLocaleString());

    const failed = stats.failed || 0;
    $("#isxs-stat-failed").text(failed.toLocaleString());
    $("#isxs-stat-failed-line").prop("hidden", failed <= 0);

    const partial = stats.partial || 0;
    $("#isxs-stat-partial").text(partial.toLocaleString());
    $("#isxs-stat-partial-line").prop("hidden", partial <= 0);

    syncRetryCard(stats);
  };

  /* ------------------------------------------------------------------
   * Bulk tools — server-side jobs
   *
   * The browser no longer schedules the work: it asks the server to start
   * a job and then only watches it. Everything that used to live in this
   * file (the resume cursor, the processed count, the denominator) now
   * lives in one job record per tool, which is why closing the tab, an
   * expired nonce or a second admin opening the page can no longer lose a
   * run's place — and why every viewer sees the same numbers.
   * ---------------------------------------------------------------- */

  // Poll cadence while something is running. The job record is a single
  // option read on the server, so this is cheap; it drops to a much slower
  // idle cadence when nothing is going on.
  const JOB_POLL_MS = 1500;
  const JOB_IDLE_POLL_MS = 15000;

  const $toolCards = $(".isxs-tool");
  const cardFor = (tool) => $('.isxs-tool[data-tool="' + tool + '"]');

  let jobs = {};
  // Whether the site can drive its own runs. False means the tab has to
  // keep ticking them (see pollJobs) — the run still survives a reload,
  // it just doesn't progress while the page is closed.
  let loopbackOk = true;
  let jobPollTimer = null;
  let jobRequestInFlight = false;
  let pollFailures = 0;

  const anyJobRunning = () =>
    Object.keys(jobs).some((tool) => jobs[tool].state === "running");

  const phaseLabel = (job) => {
    if (job.tool === "clean_server_local") {
      if (job.phase === "verifying") return cfg.i18n.serverCleanupVerifying;
      if (job.phase === "cleanup") return cfg.i18n.serverCleanupRemoving;
    }
    if (job.activity && ["guid", "cleanup"].includes(job.activity.stage)) {
      // Finalize used to show a bare label for what can be hundreds of
      // thousands of rows: show the count and, once measured, the time left.
      const f = job.activity.finalize;
      if (!f || !f.total) return cfg.i18n.finalizing;
      const step = fmt(
        job.activity.stage === "guid" ? cfg.i18n.finalizeGuid : cfg.i18n.finalizeCleanup,
        f.done.toLocaleString(),
        f.total.toLocaleString(),
      );
      const eta = f.eta > 0
        ? " · " + fmt(cfg.i18n.eta, formatDuration(f.eta * 1000), formatFinishTime(f.eta))
        : "";
      return cfg.i18n.finalizing + " " + step + eta;
    }
    if (job.phase === "extras") {
      return fmt(
        cfg.i18n.copyingExtras,
        ((job.activity && job.activity.extras_copied) || 0).toLocaleString(),
      );
    }
    if (job.phase === "index") return cfg.i18n.indexing + " " + (job.index_after || 0);
    if (job.phase === "counting") {
      return cfg.i18n.counting;
    }
    if (job.phase === "sizes") {
      return cfg.i18n.findingSizes;
    }
    if (job.phase === "rewriting") {
      const cursor = job.rewrite_cursor;
      return cfg.i18n.rewriting + (cursor ? " " + ["posts", "postmeta", "options", "termmeta"][cursor.table] + ": " + cursor.after : "");
    }
    return "";
  };

  /**
   * Paint one tool card from its job record. Called for every card on
   * every poll, so it has to be a pure function of the record — no
   * accumulated client-side state to drift out of sync.
   */
  const renderToolCard = ($card, job) => {
    const $btn = $card.find(".isxs-tool-run");
    const $stopBtn = $card.find(".isxs-tool-stop");
    const $cancelBtn = $card.find(".isxs-tool-cancel");
    const $progress = $card.find(".isxs-tool-progress");
    const $fill = $progress.find(".isxs-progress-fill");
    const $percent = $card.find(".isxs-tool-percent");
    const $count = $card.find(".isxs-tool-count");
    const $eta = $card.find(".isxs-tool-eta");
    const $errors = $card.find(".isxs-tool-errors");
    const cleanup = job && job.server_cleanup;
    $card.find(".isxs-server-cleanup-result")
      .prop("hidden", !cleanup)
      .text(cleanup ? fmt(i18n.serverCleanupResult, cleanup.folder, cleanup.deleted.toLocaleString(), cleanup.bytes, job.error_count.toLocaleString()) : "");
    const originalLabel = $card.data("originalRunLabel");
    // The idle button keeps its per-tool style (e.g. the delete tool's
    // red "Remove all files from the bucket"); while a job is RUNNING it is
    // forced to the same blue primary look as the Offload card, then the
    // original style is restored once the run settles.
    const originalRunClass =
      $card.data("originalRunBtnClass") || $btn.attr("class");
    $card.data("originalRunBtnClass", originalRunClass);

    if (!job || job.state === "cancelled") {
      $btn.attr("class", originalRunClass);
      $btn.removeAttr("hidden").prop("disabled", false).text(originalLabel);
      $stopBtn.attr("hidden", true);
      $cancelBtn.attr("hidden", true);
      $progress.attr("hidden", true);
      $eta.text("");
      $errors.attr("hidden", true).empty();
      return;
    }

    const running = job.state === "running";
    const done = job.state === "done";
    const resumable = job.state === "paused" || job.state === "error";
    // A stop the server has accepted but the runner has not reached yet —
    // it finishes the batch in flight first. Kept out of the record itself
    // so it can never be overwritten by progress, so it arrives as its own
    // field (see ISXM_Background::status_payload).
    const pausing = job.signal === "pause";
    const cancelling = job.signal === "cancel";

    // While a run is going the only useful actions are the two stops, so the
    // start button steps aside entirely rather than sitting there greyed out
    // saying "Working…" — the progress bar right below already says that,
    // and three buttons in a row read as a choice the user doesn't have.
    // The card then matches WP Offload Media: [Stop] [Cancel] while running,
    // [Cancel] [Resume] once stopped, [Start …] when idle.
    $btn.attr("class", originalRunClass);
    $btn
      .attr("hidden", running)
      .prop("disabled", false)
      .text(resumable ? cfg.i18n.resume : originalLabel);

    // Both stops are offered side by side whenever there is something to
    // stop — the same pairing WP Offload Media uses. Cancel used to appear
    // only once a run was already paused, which meant abandoning a run took
    // two round trips through a state the user never wanted to be in.
    $stopBtn
      .attr("hidden", !running)
      .prop("disabled", pausing || cancelling)
      .text(pausing ? cfg.i18n.stopping : cfg.i18n.stop);
    $cancelBtn
      .attr("hidden", !(running || resumable))
      .prop("disabled", cancelling)
      .text(cancelling ? cfg.i18n.cancelling : cfg.i18n.cancel);
    $progress.removeAttr("hidden");

    // A denominator of 0 means "not known yet" (migrate, before its
    // counting phase finishes) — show an indeterminate bar rather than a
    // percentage computed from a number nobody has yet.
    if (job.total > 0) {
      $fill.css("width", job.percent + "%");
      $percent.text(job.percent + "%");
    } else {
      $fill.css("width", running ? "5%" : "0%");
      $percent.text("");
    }

    const totalLabel =
      (!job.total_complete && job.total > 0 ? "~" : "") +
      job.total.toLocaleString();
    const statusLabel = done
      ? cfg.i18n.done
      : job.stalled
        ? (job.worker_waiting ? cfg.i18n.workerWaiting : job.restart_sent ? cfg.i18n.restartSent : cfg.i18n.stalled)
        : job.state === "paused"
          ? cfg.i18n.stopped
          : job.state === "error"
            ? cfg.i18n.error
            : "";

    $count.text(
      fmt(
        i18n.items,
        job.total > 0
          ? job.processed.toLocaleString() + "/" + totalLabel
          : job.processed.toLocaleString(),
      ) + (statusLabel ? " — " + statusLabel : ""),
    );

    const elapsedStr =
      job.elapsed_seconds > 0
        ? formatDuration(job.elapsed_seconds * 1000)
        : "";

    if (running) {
      const phase = phaseLabel(job);
      if (phase) {
        $eta.text(
          elapsedStr ? fmt(i18n.elapsedParen, phase, elapsedStr) : phase,
        );
      } else {
        const parts = [];
        if (elapsedStr) {
          parts.push(fmt(i18n.elapsed, elapsedStr));
        }
        if (job.eta_seconds > 0) {
          parts.push(
            fmt(
              i18n.eta,
              formatDuration(job.eta_seconds * 1000),
              formatFinishTime(job.eta_seconds),
            ),
          );
        } else if (!loopbackOk) {
          parts.push(cfg.i18n.keepTabOpen);
        }
        $eta.text(parts.join(" · "));
      }
    } else if (done) {
      $eta.text(
        elapsedStr ? fmt(i18n.doneIn, elapsedStr) : "",
      );
    } else if (resumable) {
      $eta.text(
        elapsedStr ? fmt(i18n.pausedAfter, elapsedStr) : "",
      );
    } else if (job.state === "cancelled") {
      $eta.text(
        elapsedStr ? fmt(i18n.cancelledAfter, elapsedStr) : "",
      );
    } else {
      $eta.text("");
    }

    // Errors are re-rendered wholesale from the record rather than
    // appended as they arrive: the record is the full (capped) list, so
    // this can't drift or duplicate across polls. Copied, not aliased —
    // pushing the run message onto job.errors itself would append one more
    // copy of it on every single poll.
    $errors.empty();
    const lines = (job.errors || []).slice();
    if (job.message) {
      lines.push(job.message);
    }
    if (lines.length) {
      lines.forEach((line) => $errors.append($("<li>").text(line)));
      if (job.error_count > lines.length) {
        $errors.append(
          $("<li>").text(
            fmt(
              i18n.andMore,
              (job.error_count - lines.length).toLocaleString(),
            ),
          ),
        );
      }
      if (job.error_count > 0 && cfg.mediaFailedUrl) {
        $errors.append(
          $('<li class="isxs-tool-errors-summary">')
            .text(fmt(i18n.failedCount, job.error_count.toLocaleString()))
            .append(
              $("<a>")
                .attr("href", cfg.mediaFailedUrl)
                .text(i18n.viewInMedia),
            ),
        );
      }
      $errors.removeAttr("hidden");
    } else {
      $errors.attr("hidden", true);
    }
  };

  /**
   * Fold one server response into the UI. Every job endpoint answers with
   * the same payload, so start/pause/cancel/poll all land here.
   */
  // Sync card's "last checked" line — updated from every job-status poll
  // (not just its own refresh button) so it stays current without extra
  // requests. Queried by selector rather than cached because the sync card
  // may not exist in the DOM yet when this file first runs.
  // `clean` is the verdict of that last scan — true (everything matched),
  // false (differences found), or null/undefined when there is none to go
  // on. It drives both the label and the badge colour, so the badge itself
  // reports the outcome instead of only saying when it last looked. The
  // `data-state` attribute is what admin.css keys the green/red styling
  // off, and it must be written here too — leaving it at whatever PHP
  // rendered on page load froze the badge grey after the first scan.
  const updateSyncStatusLine = (lastRun, stale, clean) => {
    const $badge = $(".isxs-sync-status");
    const $text = $(".isxs-sync-status-text");
    if (!$text.length) {
      return;
    }
    const when =
      Math.floor((Date.now() / 1000 - lastRun) / 86400) <= 0
        ? i18n.checkedToday
        : fmt(
            i18n.checkedDaysAgo,
            Math.floor((Date.now() / 1000 - lastRun) / 86400),
          );

    let text;
    let state;
    if (!lastRun) {
      text = i18n.neverChecked;
      state = "unknown";
    } else if (clean === true) {
      text = i18n.allMatch;
      state = "ok";
    } else if (clean === false) {
      text = i18n.mismatch;
      state = "error";
    } else {
      text = when;
      state = "ok";
    }
    if (lastRun && stale) {
      text += i18n.staleCheck;
    }

    $text.text(text);
    // The timestamp still has to be reachable once the verdict takes over
    // the label.
    $badge.attr("data-state", state).attr("title", lastRun ? when : "");
  };

  // Header "Migrated" widget — same numbers as the Migrate card, compact.
  const renderMigrateWidget = (job, last) => {
    const $state = $("#isxs-migrate-state");
    // The done record is pruned after 30 min — fall back to the last
    // completed migration so the widget keeps showing 100%.
    if (!job && last) {
      job = { state: "done", percent: 100, total: last.total, processed: last.processed };
    }
    if (!job) {
      $("#isxs-migrate-percent").text("0%");
      $("#isxs-migrate-fill").css("width", "0%");
      $("#isxs-migrate-done").text("0");
      $("#isxs-migrate-remaining").text("—");
      $state.text($state.data("empty"));
      return;
    }
    const running = job.state === "running";
    // Same rule as the card: total 0 means "not counted yet".
    if (job.total > 0) {
      $("#isxs-migrate-percent").text(job.percent + "%");
      $("#isxs-migrate-fill").css("width", job.percent + "%");
      $("#isxs-migrate-remaining").text(
        Math.max(job.total - job.processed, 0).toLocaleString(),
      );
    } else {
      $("#isxs-migrate-percent").text("");
      $("#isxs-migrate-fill").css("width", running ? "5%" : "0%");
      $("#isxs-migrate-remaining").text("—");
    }
    $("#isxs-migrate-done").text(job.processed.toLocaleString());
    $state.text(
      job.state === "done"
        ? cfg.i18n.done
        : job.stalled
          ? cfg.i18n.stalled
          : job.state === "paused"
            ? cfg.i18n.stopped
            : job.state === "error"
              ? cfg.i18n.error
              : cfg.i18n.working,
    );
  };

  // Offload Status panel: one row per "Upload server folders" folder, under
  // the uploads row, plus a button while any of their files are left.
  const renderServerFolderRows = (rows) => {
    if (!Array.isArray(rows)) return;
    lastServerRows = rows;
    renderStatusFoot();
    const $body = $("#isxs-status-rows");
    $body.find(".isxs-status-folder-row").remove();
    let left = 0;
    rows.forEach((r) => {
      left += r.remaining;
      $("<tr class='isxs-status-folder-row'>")
        .append($("<td>").text(r.path))
        .append($("<td class='isxs-status-num'>").text(r.offloaded.toLocaleString()))
        .append($("<td class='isxs-status-num'>").text(r.remaining.toLocaleString()))
        .appendTo($body);
    });

  };

  const $deleteMode = $("#isxs-delete-mode");
  const setDeleteMode = (tool) => {
    const $card = $deleteMode.closest(".isxs-tool");
    const $opt = $deleteMode.find('option[value="' + tool + '"]');
    if (!$card.length || !$opt.length) return;
    $deleteMode.val(tool);
    $card.attr("data-tool", tool).data("tool", tool);
    $card.data("originalRunLabel", $opt.data("button"));
    $card.find(".isxs-tool-body > p").first().text($opt.data("desc"));
    $card.find(".isxs-tool-run").text($opt.data("button"));
  };
  // A run owns the delete card and its folder until it finishes or is cancelled.
  const syncDeleteCard = () => {
    if (!$deleteMode.length) return;
    const busy = ["remove", "clean_local", "clean_server_local"].find(
      (t) => jobs[t] && ["running", "paused", "error"].includes(jobs[t].state),
    );
    if (busy && $deleteMode.val() !== busy) setDeleteMode(busy);
    $deleteMode.prop("disabled", !!busy);
    $("#isxs-cleanup-folder-field").prop("hidden", !!busy || $deleteMode.val() !== "clean_server_local");
  };
  $deleteMode.on("change", () => {
    setDeleteMode($deleteMode.val());
    syncDeleteCard();
    renderToolCard($deleteMode.closest(".isxs-tool"), jobs[$deleteMode.val()]);
  });

  const applyJobPayload = (res) => {
    if (!res || !res.success || !res.data) {
      return false;
    }
    const data = res.data;

    // Every response re-mints the nonce, so a page left open overnight (or
    // a run that outlives the 24h nonce lifetime) keeps working instead of
    // failing with an unexplained error on the next click.
    if (data.nonce) {
      cfg.nonce = data.nonce;
    }
    if (typeof data.loopback !== "undefined") {
      loopbackOk = !!data.loopback;
    }
    if (typeof data.sync_last_run !== "undefined") {
      updateSyncStatusLine(
        data.sync_last_run,
        data.sync_stale,
        data.sync_clean,
      );
    }
    // Jobs first: applyStats() below decides whether the retry card is
    // visible, and that decision reads the running state from here.
    jobs = data.jobs || {};
    renderMigrateWidget(jobs.migrate, data.migrate_last);
    renderServerFolderRows(data.server_folders);

    // Keep the header's quick-offload button honest while a run is going.
    const offJob = jobs.offload;
    const offRunning = !!(offJob && offJob.state === "running");
    // .html(), not .text(): the label carries the remaining-count <span>,
    // which .text() used to wipe for good after the first run.
    const $offBtn = $(".isxs-status-offload-btn");
    if (!$offBtn.data("label")) $offBtn.data("label", $offBtn.html());
    $offBtn
      .prop("disabled", offRunning)
      .html(offRunning ? $("<span>").text(cfg.i18n.working).html() : $offBtn.data("label"));

    if (data.stats) {
      cfg.stats = data.stats;
      applyStats(data.stats);
    }

    syncDeleteCard();
    $toolCards.each((index, el) => {
      const $card = $(el);
      renderToolCard($card, jobs[$card.data("tool")]);
    });

    // Only one job runs at a time. While one card is running, disable the
    // other cards' start buttons with an explanatory tooltip — a refused
    // start would otherwise just flash an error toast and leave the card
    // looking like nothing happened (no progress row ever appears).
    const runningTool = Object.keys(jobs).find(
      (t) => jobs[t] && jobs[t].state === "running",
    );
    $(".isxs-tool .isxs-tool-run").each(function () {
      const $run = $(this);
      const $card = $(this).closest(".isxs-tool");
      if (runningTool && $card.data("tool") !== runningTool) {
        $run
          .prop("disabled", true)
          .attr(
            "title",
            i18n.otherJobRunning,
          );
      } else {
        $run.removeAttr("title");
      }
    });
    return true;
  };

  const scheduleJobPoll = (delay) => {
    clearTimeout(jobPollTimer);
    jobPollTimer = setTimeout(
      pollJobs,
      typeof delay === "number" ? delay : anyJobRunning() ? JOB_POLL_MS : JOB_IDLE_POLL_MS,
    );
  };

  /**
   * One poll. In loopback mode this only reads state; without loopback the
   * very same call also drives one slice of work, which is what keeps the
   * fallback mode honest — one code path, two ways of being driven.
   */
  const pollJobs = () => {
    if (jobRequestInFlight) {
      scheduleJobPoll();
      return;
    }
    // Nothing to watch and nothing to drive — stay quiet until a click.
    if (!anyJobRunning() && !Object.keys(jobs).length) {
      scheduleJobPoll(JOB_IDLE_POLL_MS);
      return;
    }

    const running = anyJobRunning();
    // A running job whose driver went quiet (loopback killed by the host,
    // PHP fatal) is nudged straight from here rather than waiting for the
    // cron healthcheck to notice.
    const needsDriving =
      running && (!loopbackOk || Object.keys(jobs).some((t) => jobs[t].stalled));

    jobRequestInFlight = true;
    $.ajax({ url: cfg.ajaxUrl, method: "POST", timeout: needsDriving ? 130000 : 30000, data: {
      action: needsDriving ? "isxs_job_tick" : "isxs_job_status",
      nonce: cfg.nonce,
    } })
      .done((res) => {
        pollFailures = 0;
        applyJobPayload(res);
      })
      .fail((xhr) => {
        pollFailures++;
        if (xhr && (xhr.status === 403 || xhr.status === 401)) {
          showToast(cfg.i18n.sessionExpired, true);
        }
      })
      .always(() => {
        jobRequestInFlight = false;
        // Back off on repeated transport failures instead of hammering a
        // server that is already unhappy. The run itself is unaffected —
        // it lives on the server, not in this loop.
        scheduleJobPoll(
          pollFailures > 0 ? Math.min(2000 * pollFailures, 30000) : undefined,
        );
      });
  };

  /**
   * Shared sender for the job actions. Renders the response immediately so
   * a click feels instant instead of waiting for the next poll tick.
   */
  const jobAction = (action, tool, extra) => {
    $.post(
      cfg.ajaxUrl,
      $.extend({ action: action, nonce: cfg.nonce, tool: tool }, extra || {}),
    )
      .done((res) => {
        if (res && res.success) {
          applyJobPayload(res);
          scheduleJobPoll(500);
        } else {
          showToast((res && res.data && res.data.message) || cfg.i18n.error, true);
          // A refused start leaves the card mid-click — re-read the real
          // state rather than leaving a disabled button behind.
          scheduleJobPoll(0);
        }
      })
      .fail((xhr) => {
        showToast(
          xhr && (xhr.status === 403 || xhr.status === 401)
            ? cfg.i18n.sessionExpired
            : cfg.i18n.error,
          true,
        );
        scheduleJobPoll(0);
      });
  };

  // The retry card is meaningless with nothing to retry, so it ships hidden
  // and appears/disappears as the failure count changes — including right
  // after a run, without a page reload.
  // Cards that only matter while their count is non-zero.
  const syncRetryCard = (stats) => {
    if (!stats || typeof stats.failed === "undefined") {
      return;
    }
    [
      ["retry_failed", stats.failed],
    ].forEach(([tool, count]) => {
      const $card = cardFor(tool);
      if (!$card.length) {
        return;
      }
      const job = jobs[tool];
      // Never yank the card out from under a run that's still going.
      if (count > 0 || (job && job.state === "running")) {
        $card.removeAttr("hidden");
      } else {
        $card.attr("hidden", true);
      }
    });
  };

  $(".isxs-tool .isxs-tool-run").on("click", (e) => {
    const $card = $(e.currentTarget).closest(".isxs-tool");
    const tool = $card.data("tool");
    const job = jobs[tool];
    const resume = !!(job && (job.state === "paused" || job.state === "error"));

    if (tool === "clean_local" && !resume && !window.confirm(cfg.i18n.confirmCleanLocal)) {
      return;
    }
    if (tool === "remove" && !resume && !window.confirm(cfg.i18n.confirmRemove)) {
      return;
    }
    const extra = resume ? { resume: 1 } : {};
    if (tool === "clean_server_local" && !resume) {
      const folder = $("#isxs-cleanup-folder").val();
      if (!folder) {
        showToast(cfg.i18n.chooseCleanupFolder, true);
        return;
      }
      if (!window.confirm(fmt(cfg.i18n.confirmCleanServer, folder))) return;
      extra.folder = folder;
    }

    // Optimistic: swap to the running layout now — start button away, stops
    // in its place — and let the response (or the next poll) confirm it. A
    // refused start repaints from the real record, so nothing sticks.
    const $runBtn = $(e.currentTarget);
    if (!$card.data("originalRunBtnClass")) {
      $card.data("originalRunBtnClass", $runBtn.attr("class"));
    }
    $runBtn.attr("hidden", true);
    $card
      .find(".isxs-tool-stop")
      .removeAttr("hidden")
      .prop("disabled", false)
      .text(cfg.i18n.stop);
    $card
      .find(".isxs-tool-cancel")
      .removeAttr("hidden")
      .prop("disabled", false)
      .text(cfg.i18n.cancel);
    // Show the progress row immediately so the click visibly does
    // something — the server response (or the next poll) fills it in.
    $card.find(".isxs-tool-progress").removeAttr("hidden");
    $card.find(".isxs-tool-eta").text("");
    jobAction("isxs_job_start", tool, extra);
  });

  $(".isxs-tool .isxs-tool-stop").on("click", (e) => {
    const $card = $(e.currentTarget).closest(".isxs-tool");
    $(e.currentTarget).prop("disabled", true).text(cfg.i18n.stopping);
    // The batch already in flight finishes server-side (there is no
    // per-item cancel token) and its work is counted before the job
    // settles — nothing is lost and nothing is redone on resume.
    jobAction("isxs_job_pause", $card.data("tool"));
  });

  // Discards the run's cursor. The work already done is never touched — a
  // later fresh start still skips completed items on its own, it just
  // rescans from the beginning to find them. Available while a run is
  // going as well as once it is stopped, so walking away from a run takes
  // one click rather than "Stop" and then "Cancel".
  $(".isxs-tool .isxs-tool-cancel").on("click", (e) => {
    const $card = $(e.currentTarget).closest(".isxs-tool");
    const job = jobs[$card.data("tool")];
    // Only worth asking while there is a cursor to lose. A run that never
    // got going has nothing to throw away.
    if (job && job.processed > 0 && !window.confirm(cfg.i18n.confirmCancel)) {
      return;
    }
    $(e.currentTarget).prop("disabled", true).text(cfg.i18n.cancelling);
    jobAction("isxs_job_cancel", $card.data("tool"));
  });

  /* ------------------------------------------------------------------
   * Reset all tools' UI + re-sync connection status and stats — used both
   * by the manual "Reset all in Tools" button and automatically after a
   * settings change that switches the destination bucket, since a resume
   * cursor aimed at a bucket that is no longer configured is meaningless.
   * Server-side work is never touched; this only forgets "where we
   * stopped".
   * ---------------------------------------------------------------- */

  function resetToolsUI() {
    // One request, not one per card: the server stops anything running and
    // drops every cursor together, so there is no window where half the
    // tools have been reset and half have not.
    $.post(cfg.ajaxUrl, { action: "isxs_job_reset", nonce: cfg.nonce })
      .done((res) => {
        applyJobPayload(res);
        scheduleJobPoll(JOB_IDLE_POLL_MS);
      })
      .fail(() => {
        showToast(cfg.i18n.error, true);
      });
  }

  /**
   * The wall-clock time a run is expected to land on, from its remaining
   * seconds. Rendered in the viewer's own timezone (the server's ETA is a
   * duration, deliberately, so it can't disagree with the reader's clock).
   *
   * A run that finishes past midnight gets the day spelled out — "done
   * around 02:15" on its own would read as "in a few minutes" at 11pm.
   */
  const formatFinishTime = (etaSeconds) => {
    const finish = new Date(Date.now() + etaSeconds * 1000);
    const time = finish.toLocaleTimeString(cfg.locale || undefined, {
      hour: "2-digit",
      minute: "2-digit",
    });

    const startOfToday = new Date();
    startOfToday.setHours(0, 0, 0, 0);
    const dayDiff = Math.floor((finish - startOfToday) / 86400000);

    if (dayDiff === 0) {
      return fmt(i18n.timeAt, time);
    }
    if (dayDiff === 1) {
      return fmt(i18n.tomorrowAt, time);
    }
    return fmt(
      i18n.dateAt,
      finish.toLocaleDateString(cfg.locale || undefined, {
        day: "numeric",
        month: "short",
      }),
      time,
    );
  };

  const formatDuration = (ms) => {
    if (!isFinite(ms) || ms <= 0) {
      return i18n.zeroSec;
    }
    const totalSec = Math.round(ms / 1000);
    const h = Math.floor(totalSec / 3600);
    const m = Math.floor((totalSec % 3600) / 60);
    const s = totalSec % 60;
    if (h > 0) {
      return fmt(i18n.hrMin, h, m);
    }
    if (m > 0) {
      return fmt(i18n.minSec, m, s);
    }
    return fmt(i18n.sec, s);
  };



  /* ------------------------------------------------------------------
   * Sync/Verify tool — scan the REAL bucket, diff against tracking meta
   * (the Overview numbers and every tool's skip decision read postmeta,
   * so files deleted out-of-band leave stale records behind; this tool
   * finds them and, on apply, drops the records so Offload/Migrate treat
   * those attachments as pending again).
   * ---------------------------------------------------------------- */

  const $syncCard = $(".isxs-sync-card");
  if ($syncCard.length) {
    const $syncRun = $syncCard.find(".isxs-sync-run");
    const $syncApply = $syncCard.find(".isxs-sync-apply");
    const $syncProgress = $syncCard.find(".isxs-tool-progress");
    const $syncFill = $syncProgress.find(".isxs-progress-fill");
    const $syncCount = $syncCard.find(".isxs-tool-count");
    const $syncEta = $syncCard.find(".isxs-tool-eta");
    const $syncErrors = $syncCard.find(".isxs-tool-errors");
    const $syncResult = $syncCard.find(".isxs-sync-result");
    const $syncSummary = $syncCard.find(".isxs-sync-summary");
    const $syncSample = $syncCard.find(".isxs-sync-sample");

    // Lowercase alphanumeric so it survives the server's sanitize_key().
    // The scan state lives server-side keyed by this, and the apply step
    // reuses the same id to find what the scan found.
    const syncRunId = () =>
      "s" + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);

    let syncBusy = false;

    const $syncOrphanRun = $syncCard.find(".isxs-sync-orphan-run");
    const $syncOrphanActions = $syncCard.find(".isxs-sync-orphan-actions");

    // Returns whether the scan came back clean, so the caller can paint the
    // status badge to match (green vs red) — the badge IS the "everything
    // matches" message now, there is no separate line under the card.
    const renderSyncResult = (r) => {
      const stale = (r.stale_ids || []).length;
      const partial = (r.partial_ids || []).length;
      const dataLoss = (r.data_loss_ids || []).length;
      const orphan = r.orphan || 0;
      const outside = r.outside_prefix || 0;
      $syncSummary.empty();
      $syncSample.empty();

      // Everything matches — nothing to show below the card at all.
      if (stale === 0 && partial === 0 && orphan === 0 && outside === 0) {
        $syncResult.attr("hidden", true);
        $syncApply.attr("hidden", true);
        $syncOrphanRun.attr("hidden", true);
        $syncOrphanActions.attr("hidden", true);
        return true;
      }

      // One short line per finding — the card lives on the Overview, so
      // the result has to stay compact; the buttons carry the next step.
      if (stale > 0) {
        $syncSummary.append(
          $("<p class='isxs-sync-stale'>").text(
            fmt(i18n.staleFound, stale.toLocaleString()),
          ),
        );
      }
      if (dataLoss > 0) {
        $syncSummary.append(
          $("<p class='isxs-sync-stale'>").text(
            fmt(i18n.dataLossOf, dataLoss.toLocaleString()),
          ),
        );
      }
      if (partial > 0) {
        $syncSummary.append(
          $("<p class='isxs-sync-orphan'>").text(
            fmt(i18n.partialFound, partial.toLocaleString()),
          ),
        );
      }
      if (orphan > 0) {
        $syncSummary.append(
          $("<p class='isxs-sync-orphan'>").text(
            fmt(i18n.orphanFound, orphan.toLocaleString()),
          ),
        );
      }
      if (outside > 0) {
        $syncSummary.append(
          $("<p class='isxs-sync-orphan'>").text(
            fmt(i18n.outsideFound, outside.toLocaleString()),
          ),
        );
      }

      const sample = r.orphan_sample || [];
      if (sample.length) {
        const $ul = $("<ul>");
        sample.slice(0, 5).forEach((key) => {
          $ul.append($("<li>").text(key));
        });
        $syncSample.append($ul);
      }

      $syncResult.removeAttr("hidden");
      // Same attr-based show/hide convention as the rest of the file —
      // jQuery's .toggle() wouldn't lift the `hidden` attribute itself.
      if (stale > 0) {
        $syncApply.removeAttr("hidden");
      } else {
        $syncApply.attr("hidden", true);
      }
      $syncApply.text(fmt(i18n.clearStaleN, stale.toLocaleString()));

      if (orphan > 0) {
        $syncOrphanRun.removeAttr("hidden").text(fmt(i18n.deleteOrphansN, orphan.toLocaleString()));
        $syncOrphanActions.removeAttr("hidden");
      } else {
        $syncOrphanRun.attr("hidden", true);
        $syncOrphanActions.attr("hidden", true);
      }

      return false;
    };

    const syncFinish = (ok, result, message) => {
      syncBusy = false;
      $syncRun.prop("disabled", false).text(i18n.syncRun);
      $syncEta.text("");
      if (ok) {
        // The bar has done its job; leaving it on screen at 100% next to a
        // "0 items" counter just looked like the run was still going.
        $syncProgress.attr("hidden", true);
        $syncFill.css("width", "100%");
        $syncCount.text(fmt(i18n.items, 0));
        const clean = renderSyncResult(result || {});
        // The server just marked this scan as the new last-run — reflect
        // it (and its verdict) immediately instead of waiting for the next
        // poll tick.
        updateSyncStatusLine(Math.floor(Date.now() / 1000), false, clean);
      } else {
        $syncProgress.attr("hidden", true);
        $syncFill.css("width", "5%");
        // A scan that couldn't finish proves nothing about the bucket, but
        // it must not keep claiming the previous verdict either.
        $syncCard
          .find(".isxs-sync-status")
          .attr("data-state", "error")
          .find(".isxs-sync-status-text")
          .text(i18n.syncFailed);
        if (message) {
          $syncErrors.removeAttr("hidden").append($("<li>").text(message));
        }
      }
    };

    $syncRun.on("click", () => {
      if (syncBusy) {
        return;
      }
      syncBusy = true;
      const runId = syncRunId();
      $syncCard.data("syncRunId", runId);

      $syncRun.prop("disabled", true).text(i18n.syncing);
      $syncApply.attr("hidden", true);
      $syncResult.attr("hidden", true);
      $syncErrors.attr("hidden", true).empty();
      // Neither the old verdict nor "Sync failed" from a previous
      // attempt should stand while this run is still deciding.
      $syncCard
        .find(".isxs-sync-status")
        .attr("data-state", "unknown")
        .find(".isxs-sync-status-text")
        .text(i18n.syncChecking);
      $syncEta.text(i18n.syncScanning);
      $syncProgress.removeAttr("hidden");
      $syncFill.css("width", "5%");
      $syncCount.text(fmt(i18n.items, 0));

      // Each batch response reports only what THIS request processed —
      // accumulate for a running total across the whole scan.
      let scanProcessed = 0;
      const step = () => {
        $.post(cfg.ajaxUrl, {
          action: "isxs_sync_scan",
          nonce: cfg.nonce,
          run_id: runId,
        })
          .done((res) => {
            if (!res || !res.success || !res.data) {
              syncFinish(
                false,
                null,
                (res && res.data && res.data.message) || cfg.i18n.error,
              );
              return;
            }
            // Long scans can outlive the nonce the page was rendered with.
            if (res.data.nonce) {
              cfg.nonce = res.data.nonce;
            }
            scanProcessed += res.data.processed || 0;
            $syncCount.text(fmt(i18n.items, scanProcessed.toLocaleString()));
            (res.data.errors || []).forEach((err) => {
              $syncErrors.removeAttr("hidden").append($("<li>").text(err));
            });
            if (res.data.done) {
              syncFinish(true, res.data.result || {});
            } else if (res.data.stalled) {
              syncFinish(false, null);
            } else {
              step();
            }
          })
          .fail(() => {
            syncFinish(false, null, cfg.i18n.connectionLost);
          });
      };
      step();
    });

    $syncApply.on("click", () => {
      if (syncBusy) {
        return;
      }
      syncBusy = true;
      $syncApply.prop("disabled", true).text(i18n.clearing);

      $.post(cfg.ajaxUrl, {
        action: "isxs_sync_apply",
        nonce: cfg.nonce,
        run_id: $syncCard.data("syncRunId") || "",
      })
        .done((res) => {
          if (!res || !res.success || !res.data) {
            syncFinish(
              false,
              null,
              (res && res.data && res.data.message) || cfg.i18n.error,
            );
            return;
          }
          if (res.data.nonce) {
            cfg.nonce = res.data.nonce;
          }
          if (res.data.stats) {
            cfg.stats = res.data.stats;
            applyStats(res.data.stats);
          }
          const cleaned = res.data.processed || 0;
          const dataLoss = res.data.data_loss || 0;
          const $msg = $("<p class='isxs-sync-stale'>").text(
            fmt(i18n.staleCleared, cleaned.toLocaleString()),
          );
          $syncSummary.empty().append($msg);
          if (dataLoss > 0) {
            $syncSummary.append(
              $("<p class='isxs-sync-stale'>").text(
                fmt(i18n.dataLoss, dataLoss.toLocaleString()),
              ),
            );
          }
          $syncResult.removeAttr("hidden");
          $syncApply.attr("hidden", true);
          syncBusy = false;
          $syncApply.prop("disabled", false).text(i18n.clearStale);
        })
        .fail(() => {
          syncFinish(false, null, cfg.i18n.connectionLost);
        });
    });

    // Orphan cleanup — a second, destructive pass that re-lists the bucket
    // and deletes objects under the current prefix that no attachment
    // references. Confirmed before starting, batched like the scan.
    const orphanFinishError = (message) => {
      syncBusy = false;
      $syncOrphanRun.prop("disabled", false).text(i18n.deleteOrphans);
      syncFinish(false, null, message);
    };

    $syncOrphanRun.on("click", () => {
      if (syncBusy) {
        return;
      }
      if (
        !window.confirm(
          i18n.confirmOrphans,
        )
      ) {
        return;
      }
      syncBusy = true;
      const runId = syncRunId();

      $syncOrphanRun.prop("disabled", true).text(i18n.deleting);
      $syncApply.attr("hidden", true);
      $syncErrors.attr("hidden", true).empty();
      $syncEta.text(i18n.orphanListing);
      $syncProgress.removeAttr("hidden");
      $syncFill.css("width", "5%");
      $syncCount.text(fmt(i18n.items, 0));

      let orphanProcessed = 0;
      const step = () => {
        $.post(cfg.ajaxUrl, {
          action: "isxs_sync_orphan_cleanup",
          nonce: cfg.nonce,
          run_id: runId,
        })
          .done((res) => {
            if (!res || !res.success || !res.data) {
              orphanFinishError(
                (res && res.data && res.data.message) || cfg.i18n.error,
              );
              return;
            }
            if (res.data.nonce) {
              cfg.nonce = res.data.nonce;
            }
            orphanProcessed += res.data.processed || 0;
            $syncCount.text(fmt(i18n.items, orphanProcessed.toLocaleString()));
            (res.data.errors || []).forEach((err) => {
              $syncErrors.removeAttr("hidden").append($("<li>").text(err));
            });
            if (res.data.done) {
              const deleted = res.data.deleted || 0;
              syncBusy = false;
              $syncFill.css("width", "100%");
              $syncEta.text("");
              $syncOrphanRun.prop("disabled", false).text(i18n.deleteOrphans);
              $syncSummary
                .empty()
                .append(
                  $("<p class='isxs-sync-stale'>").text(
                    fmt(i18n.orphansDeleted, deleted.toLocaleString()),
                  ),
                );
              $syncResult.removeAttr("hidden");
              $syncOrphanActions.attr("hidden", true);
              if (res.data.stats) {
                cfg.stats = res.data.stats;
              }
            } else if (res.data.stalled) {
              orphanFinishError(null);
            } else {
              step();
            }
          })
          .fail(() => {
            orphanFinishError(cfg.i18n.connectionLost);
          });
      };
      step();
    });
  }

  /* ------------------------------------------------------------------
   * Offload Status widget (header) — dropdown toggle, refresh, quick
   * offload; and the connection editor reveal (Edit / Close buttons).
   * ---------------------------------------------------------------- */

  const $statusWidget = $(".isxs-status-widget");

  const closeStatusPanels = () => {
    $(".isxs-status-panel").attr("hidden", true);
    $statusWidget.attr("aria-expanded", "false");
  };

  if ($statusWidget.length) {
    // Two widgets (Offloaded, Migrated): each opens its own panel, and
    // only one panel is open at a time.
    $statusWidget.on("click", (e) => {
      e.stopPropagation();
      const $widget = $(e.currentTarget);
      const $panel = $widget.closest(".isxs-status-wrap").find(".isxs-status-panel");
      const open = $panel.is(":visible");
      closeStatusPanels();
      if (!open) {
        $panel.removeAttr("hidden");
        $widget.attr("aria-expanded", "true");
      }
    });
    // Click anywhere else closes the panels.
    $(document).on("click", (e) => {
      if (!$(e.target).closest(".isxs-status-wrap").length) {
        closeStatusPanels();
      }
    });
    $(".isxs-migrate-open-btn").on("click", () => {
      closeStatusPanels();
      switchTab("migrate");
    });
    // Refresh re-reads the stats directly (independent of the poll loop)
    // while the panel stays open — with a spinning icon so the click
    // visibly does something instead of silently closing.
    $(".isxs-status-refresh").on("click", () => {
      const $btn = $(".isxs-status-refresh");
      if ($btn.hasClass("is-refreshing")) {
        return;
      }
      $btn.addClass("is-refreshing");
      $.post(cfg.ajaxUrl, { action: "isxs_job_status", nonce: cfg.nonce })
        .done((res) => {
          if (res && res.success) {
            applyJobPayload(res);
            scheduleJobPoll(500);
          }
        })
        .fail(() => {
          showToast(cfg.i18n.error, true);
        })
        .always(() => {
          $btn.removeClass("is-refreshing");
        });
    });
    // Quick offload straight from the dropdown — same server-side job the
    // Tools tab's card starts.
    $(".isxs-status-offload-btn").on("click", (e) => {
      $(e.currentTarget).prop("disabled", true);
      jobAction("isxs_job_start", "offload", {});
    });
  }

  // Folder pickers: the picked folders show as removable chips; "+ Add
  // folder" opens a tree that loads each level on demand (▸). A path can
  // also be typed and added with Enter. The hidden input holds the saved
  // comma-separated value. Two instances: the Migrate source bucket (the
  // server decides on save which picked folder is the Media Library) and
  // "Upload server folders".
  // single: one folder at most (picking another replaces it).
  const folderPicker = ($field, $input, action, mediaBadge, single, allowUploads, roots) => {
    const $chips = $field.find(".isxs-folder-chips");
    const $type = $field.find(".isxs-folder-type");
    const $browse = $field.find(".isxs-folder-browse");
    const $picker = $field.find(".isxs-folder-picker");
    const $tree = $picker.find(".isxs-folder-tree");
    const $status = $picker.find(".isxs-folder-status");
    let loadedRoot = false;

    const normalize = (f) => {
      f = $.trim(f).replace(/^\/+/, "");
      return f === "" ? "" : f.endsWith("/") ? f : f + "/";
    };
    const selected = () => $input.val().split(/[,\n]+/).map(normalize).filter(Boolean);
    const media = () => (mediaBadge ? mediaBadge() : "");
    const selectable = (folder) => !roots || roots().some((root) => folder.startsWith(root));

    const renderChips = () => {
      $chips.find(".isxs-chip").remove();
      selected().forEach((folder) => {
        const $chip = $("<span class='isxs-chip'>").text(folder);
        if (media() && folder === media()) {
          $("<span class='isxs-folder-badge'>").text(cfg.i18n.folderMedia).appendTo($chip);
        }
        $("<button type='button' class='isxs-chip-remove'>")
          .attr("aria-label", cfg.i18n.folderRemove + " " + folder)
          .text("×")
          .on("click", () => setSelected(folder, false))
          .appendTo($chip);
        $chip.insertBefore($type);
      });
    };

    const setSelected = (folder, on) => {
      if (on && !selectable(folder)) {
        showToast(cfg.i18n.chooseCleanupFolder, true);
        return;
      }
      const list = single && on ? [] : selected().filter((f) => f !== folder);
      if (on) list.push(folder);
      $input.val(list.join(", ")).trigger("change");
      if (single) $tree.find("input[type=checkbox]").prop("checked", false);
      $tree.find("input[type=checkbox]").filter((i, el) => $(el).data("folder") === folder).prop("checked", on);
      renderChips();
    };

    // One level of the tree under $parent (the root <ul> or a node's <ul>).
    const loadLevel = (prefix, $list) => {
      $status.text(cfg.i18n.folderLoading);
      return $.post(cfg.ajaxUrl, { action: action, nonce: cfg.nonce, prefix: prefix, pdf: allowUploads ? 1 : 0 })
        .done((res) => {
          if (!res || !res.success) {
            $status.text((res && res.data && res.data.message) || cfg.i18n.error);
            return;
          }
          const chosen = selected();
          const folders = roots
            ? res.data.folders.filter((folder) => selectable(folder) || roots().some((root) => root.startsWith(folder)))
            : res.data.folders;
          folders.forEach((folder) => {
            const $li = $("<li class='isxs-tree-node' role='treeitem' aria-expanded='false'>");
            const $row = $("<div class='isxs-tree-row'>").appendTo($li);
            const $children = $("<ul class='isxs-tree-children' role='group' hidden>").appendTo($li);
            $("<button type='button' class='isxs-tree-toggle'>")
              .attr("aria-label", cfg.i18n.folderOpen + " " + folder)
              .text("▸")
              .on("click", (e) => {
                const open = $children.prop("hidden");
                $children.prop("hidden", !open);
                $li.attr("aria-expanded", open ? "true" : "false");
                $(e.currentTarget).text(open ? "▾" : "▸");
                if (open && !$li.data("loaded")) {
                  $li.data("loaded", true);
                  loadLevel(folder, $children).done((r) => {
                    if (r && r.success && !r.data.folders.length) $(e.currentTarget).css("visibility", "hidden");
                  });
                }
              })
              .appendTo($row);
            const $label = $("<label>").appendTo($row);
            $("<input type='checkbox'>")
              .data("folder", folder)
              .prop("disabled", !selectable(folder))
              .prop("checked", chosen.includes(folder))
              .on("change", (e) => setSelected(folder, e.currentTarget.checked))
              .appendTo($label);
            // Same folder icon as the File Manager tree.
            $label.append('<svg class="isxs-tree-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>');
            $("<span class='isxs-tree-name'>").text(folder.slice(prefix.length).replace(/\/$/, "")).appendTo($label);
            if (media() && folder === media()) {
              $("<span class='isxs-folder-badge'>").text(cfg.i18n.folderMedia).appendTo($label);
            }
            $list.append($li);
          });
          $status.text(
            prefix === "" && !folders.length ? cfg.i18n.folderEmpty : res.data.truncated ? cfg.i18n.folderMore : "",
          );
        })
        .fail(() => $status.text(cfg.i18n.error));
    };

    $browse.on("click", () => {
      const open = !$picker.prop("hidden");
      $picker.prop("hidden", open);
      $browse.attr("aria-expanded", open ? "false" : "true");
      if (!open && !loadedRoot) {
        loadedRoot = true;
        loadLevel("", $tree);
      }
    });
    $type.on("keydown", (e) => {
      if (e.key !== "Enter" && e.key !== ",") return;
      e.preventDefault();
      const folder = normalize($type.val());
      if (folder) setSelected(folder, true);
      $type.val("");
    });
    // Badges follow the server's Media Library verdict after each save.
    $input.on("isxs:media", renderChips);
    renderChips();
  };

  const cleanupRoots = () => ($("#isxs-offload-folders").val() || "").split(",")
    .map((folder) => folder.trim().replace(/\/+$/, "") + "/")
    .filter((folder) => folder !== "/" && folder !== cfg.uploadsPath);
  [
    ["#isxs-source-folders", "isxs_source_folders", () => cfg.sourceMedia],
    ["#isxs-offload-folders", "isxs_server_folders", () => cfg.uploadsPath],
    ["#isxs-pdf-folders", "isxs_server_folders", null, false, true],
    ["#isxs-pdf-backup", "isxs_server_folders", null, true],
    ["#isxs-cleanup-folder", "isxs_server_folders", null, true, false, cleanupRoots],
  ].forEach(([input, action, badge, single, allowUploads, roots]) => {
    const $field = $(input).closest(".isxs-folder-field");
    if ($field.length) folderPicker($field, $(input), action, badge, single, allowUploads, roots);
  });

  // Shrink PDFs cannot start without Ghostscript on the server.
  if ($(".isxs-gs-status").attr("data-ok") === "0") {
    $('.isxs-tool[data-tool="compress_pdf"] .isxs-tool-run').prop("disabled", true);
  }

  // Custom provider picker on the Storage card — a button + listbox
  // (native <select> can't render the provider logos). Picking an option
  // goes through the same path as the picker cards on the connections tab.
  const $providerPicker = $("#isxs-dest-provider-picker");
  const $providerMenu = $("#isxs-dest-provider-menu");

  const toggleProviderMenu = (open) => {
    if (!open) {
      $providerMenu.attr("hidden", true);
      $providerPicker.removeClass("is-open");
      $providerPicker.find(".isxs-picker-trigger").attr("aria-expanded", "false");
      return;
    }
    $providerMenu.removeAttr("hidden");
    $providerPicker.addClass("is-open");
    $providerPicker.find(".isxs-picker-trigger").attr("aria-expanded", "true");
  };

  $providerPicker.find(".isxs-picker-trigger").on("click", (e) => {
    e.stopPropagation();
    toggleProviderMenu($providerMenu.is("[hidden]"));
  });

  $providerMenu.on("click", (e) => {
    const $opt = $(e.target).closest(".isxs-picker-option");
    if (!$opt.length || $opt.hasClass("is-disabled")) {
      return;
    }
    toggleProviderMenu(false);
    selectDestinationProvider($opt.data("provider"));
  });

  // Close on outside click and on Escape (with focus restored to the trigger).
  $(document).on("click", (e) => {
    if ($providerPicker.length && !$providerPicker[0].contains(e.target)) {
      toggleProviderMenu(false);
    }
  });
  $(document).on("keydown", (e) => {
    if (e.key === "Escape" && !$providerMenu.is("[hidden]")) {
      toggleProviderMenu(false);
      $providerPicker.find(".isxs-picker-trigger").trigger("focus");
    }
  });

  /* ------------------------------------------------------------------
   * Init
   * ---------------------------------------------------------------- */

  syncConditionalFields();
  updateUrlPreview();
  applyStats(cfg.stats);

  // Captured once so a card can always be put back to its idle label —
  // reading the button text later would pick up "Resume"/"Working…"
  // instead of the original.
  $toolCards.each((index, el) => {
    const $t = $(el);
    $t.data("originalRunLabel", $t.find(".isxs-tool-run").text());
  });

  // First paint comes from the server, not from anything the browser
  // remembered: a run started in another tab (or before this page was even
  // opened) shows up correctly, and a stale local guess can never win over
  // the real record.
  if ($toolCards.length) {
    $.post(cfg.ajaxUrl, { action: "isxs_job_status", nonce: cfg.nonce })
      .done((res) => {
        applyJobPayload(res);
        scheduleJobPoll(anyJobRunning() ? 0 : JOB_IDLE_POLL_MS);
      })
      .fail(() => {
        // Even a failed first read must leave the cards in their idle
        // state rather than blank, and keep polling — the server is the
        // only place that knows what is going on.
        $toolCards.each((index, el) => renderToolCard($(el), null));
        scheduleJobPoll(5000);
      });
  }


  /* ------------------------------------------------------------------
   * Confirm dialog (OK / Cancel / ×) and "Clear old migration data"
   * ---------------------------------------------------------------- */

  const $confirm = $("#isxs-confirm-modal");
  let confirmDone = null;

  // Resolves true on OK; false on Cancel, ×, Escape or a click outside.
  const confirmModal = ({ title, text }) =>
    new Promise((resolve) => {
      confirmDone = resolve;
      $("#isxs-confirm-title").text(title);
      $confirm.find(".isxs-fm-modal-body").empty().append(
        String(text).split("\n\n").map((para) => $("<p>").text(para))
      );
      $confirm.prop("hidden", false);
      $confirm.find('.isxs-fm-modal-actions [data-modal="cancel"]').trigger("focus");
    });

  const closeConfirm = (value) => {
    $confirm.prop("hidden", true);
    const done = confirmDone;
    confirmDone = null;
    if (done) done(value);
  };

  $confirm.on("click", '[data-modal="cancel"]', () => closeConfirm(false));
  $confirm.on("click", '[data-modal="ok"]', () => closeConfirm(true));
  $confirm.on("click", (e) => { if (e.target === $confirm[0]) closeConfirm(false); });
  $confirm.on("keydown", (e) => { if (e.key === "Escape") closeConfirm(false); });

  // Clearing runs as short server steps driven from here, so the card can
  // show a percentage: deleted rows so far / the target counted once at the
  // start. Pressing the button again ("Stop") ends the loop; the server's
  // own cron carries on with whatever is left.
  const num = (n) => Number(n || 0).toLocaleString();
  let clearRun = null; // { stop: bool }
  const $clearProgress = $(".isxs-migration-clear-progress");

  const showClearProgress = (deleted, target, done) => {
    const pct = done ? 100 : target > 0 ? Math.min(99, Math.floor((deleted / target) * 100)) : 0;
    $clearProgress.prop("hidden", false);
    $clearProgress.find(".isxs-progress-fill").css("width", pct + "%");
    $clearProgress.find(".isxs-tool-percent").text(pct + "%");
    $clearProgress.find(".isxs-tool-count").text(fmt(i18n.clearProgress, num(deleted), num(Math.max(target, deleted))));
  };

  $("#isxs-migration-clear").on("click", async (e) => {
    const $btn = $(e.currentTarget);
    if (clearRun) {
      clearRun.stop = true;
      $btn.prop("disabled", true);
      return;
    }
    const text = i18n.clearBody + ($btn.data("live") === 1 ? "\n\n" + i18n.clearBodyKeep : "");
    if (!(await confirmModal({ title: i18n.clearTitle, text }))) return;

    const label = $btn.text();
    const run = (clearRun = { stop: false });
    let deleted = 0;
    let target = 0;
    $btn.removeClass("isxs-btn-danger").addClass("isxs-btn-ghost").text(i18n.clearStop);
    showClearProgress(0, 0, false);

    const finish = (message, isError) => {
      clearRun = null;
      $btn.removeClass("isxs-btn-ghost").addClass("isxs-btn-danger").text(label).prop("disabled", false);
      if (message) showToast(message, isError);
      $(document).trigger("isxs:migration-cleared");
    };

    const step = (start) =>
      $.post(cfg.ajaxUrl, { action: "isxs_migration_clear", nonce: cfg.nonce, start: start ? 1 : 0 })
        .done((res) => {
          if (!res || !res.success) {
            finish((res && res.data && res.data.message) || i18n.clearFailed, true);
            return;
          }
          const d = res.data;
          if (typeof d.target === "number") target = d.target;
          deleted += Number(d.deleted || 0);
          $("[data-migration-size]").text(d.label);
          showClearProgress(deleted, target, d.done);
          if (d.done) {
            finish(i18n.cleared, false);
            $btn.prop("disabled", d.rows === 0);
            setTimeout(() => $clearProgress.prop("hidden", true), 2000);
          } else if (run.stop) {
            finish(i18n.clearStopped, false);
          } else {
            step(false);
          }
        })
        .fail(() => finish(i18n.clearFailed, true));

    step(true);
  });

  /* ------------------------------------------------------------------
   * "Re-optimize existing images" — loops ~5 s server steps on `after`
   * ---------------------------------------------------------------- */

  let reoptRun = null;
  $("#isxs-reoptimize").on("click", async function () {
    const $btn = $(this);
    const $progress = $("#isxs-reoptimize-progress");
    if (reoptRun) {
      reoptRun.stop = true;
      $btn.prop("disabled", true);
      return;
    }
    if (!(await confirmModal({ title: i18n.reoptTitle, text: i18n.reoptBody }))) return;

    const label = $btn.text();
    const run = (reoptRun = { stop: false });
    let checked = 0;
    let replaced = 0;
    let total = 0;
    $btn.text(i18n.reoptStop);
    $progress.prop("hidden", false).text(fmt(i18n.reoptProgress, 0, "…", 0));

    const finish = (message, isError) => {
      reoptRun = null;
      $btn.text(label).prop("disabled", false);
      if (message) showToast(message, isError);
    };

    const step = (after, start) =>
      $.post(cfg.ajaxUrl, { action: "isxs_reoptimize", nonce: cfg.nonce, after, start: start ? 1 : 0 })
        .done((res) => {
          if (!res || !res.success) {
            finish((res && res.data && res.data.message) || i18n.reoptFailed, true);
            return;
          }
          const d = res.data;
          if (typeof d.total === "number") total = d.total;
          checked += Number(d.processed || 0);
          replaced += Number(d.replaced || 0);
          $progress.text(fmt(i18n.reoptProgress, checked, total || "…", replaced));
          if (d.done) finish(i18n.reoptDone, false);
          else if (run.stop) finish(i18n.reoptStopped, false);
          else step(d.after, false);
        })
        .fail(() => finish(i18n.reoptFailed, true));

    step(0, true);
  });

  /* ------------------------------------------------------------------
   * "View details" of the leftover migration data
   * ---------------------------------------------------------------- */

  const KINDS = [
    ["url", "kindUrl"],
    ["replay", "kindReplay"],
    ["guid", "kindGuid"],
    ["cleanup", "kindCleanup"],
  ];
  const $details = $("#isxs-migration-details");
  const $sample = $details.find(".isxs-migration-sample");
  let sampleQuery = null; // { run, kind, after, label }

  const runDate = (ts) => {
    if (!ts) return i18n.unknownDate;
    try {
      return new Intl.DateTimeFormat(cfg.locale || undefined, { dateStyle: "medium", timeStyle: "short" }).format(new Date(ts * 1000));
    } catch (err) {
      return new Date(ts * 1000).toLocaleString();
    }
  };

  const renderRuns = (runs) => {
    const $table = $details.find(".isxs-migration-runs").empty();
    if (!runs.length) {
      $table.append($("<tbody>").append($("<tr>").append($("<td>").text(i18n.noData))));
      return;
    }
    const $head = $("<tr>").append($("<th>").text(i18n.colRun), $("<th>").text(i18n.colStatus));
    KINDS.forEach(([, key]) => $head.append($("<th>").addClass("is-num").text(i18n[key])));
    $head.append($("<th>").addClass("is-num").text(i18n.colTotal));
    const $body = $("<tbody>");
    runs.forEach((run) => {
      const date = runDate(run.started);
      const $tr = $("<tr>").toggleClass("is-live", !!run.live).append(
        $("<td>").text(date),
        $("<td>").append($("<span>").addClass("isxs-run-badge").toggleClass("is-live", !!run.live).text(run.live ? i18n.runLive : i18n.runOld))
      );
      KINDS.forEach(([kind, key]) => {
        const n = run.counts[kind] || 0;
        const $td = $("<td>").addClass("is-num");
        if (n > 0) {
          $td.append(
            $('<button type="button" class="isxs-linklike">')
              .text(num(n))
              .data({ run: run.run_id, kind, label: fmt(i18n.sampleTitle, i18n[key], date) })
          );
        } else {
          $td.text("0");
        }
        $tr.append($td);
      });
      $tr.append($("<td>").addClass("is-num").append($("<strong>").text(num(run.total))));
      $body.append($tr);
    });
    $table.append($("<thead>").append($head), $body);
  };

  const loadRuns = () => {
    $details.find(".isxs-migration-runs").empty().append($("<tbody>").append($("<tr>").append($("<td>").text(i18n.loading))));
    $sample.prop("hidden", true);
    $.post(cfg.ajaxUrl, { action: "isxs_migration_breakdown", nonce: cfg.nonce })
      .done((res) => {
        if (res && res.success) renderRuns(res.data.runs || []);
        else showToast((res && res.data && res.data.message) || i18n.loadFailed, true);
      })
      .fail(() => showToast(i18n.loadFailed, true));
  };

  const sampleCells = (kind, item) => {
    if (kind === "url") return [$("<td>").text(item.old), $("<td>").text(item.new)];
    if (kind === "replay") return [$("<td>").text(item.url)];
    if (kind === "guid") {
      const a = item.attachment || {};
      const label = "#" + a.id + (a.title ? " — " + a.title : "");
      return [$("<td>").append(a.edit ? $("<a>").attr({ href: a.edit, target: "_blank", rel: "noopener" }).text(label) : $("<span>").text(label))];
    }
    return [
      $("<td>").text(item.path),
      $("<td>").append($("<span>").addClass("isxs-run-badge").toggleClass("is-live", !!item.exists).text(item.exists ? i18n.fileExists : i18n.fileGone)),
    ];
  };
  const sampleHead = (kind) => {
    if (kind === "url") return [i18n.colOld, i18n.colNew];
    if (kind === "replay") return [i18n.colUrl];
    if (kind === "guid") return [i18n.colMedia];
    return [i18n.colFile, i18n.colStatus];
  };

  const loadSample = (append) => {
    const q = sampleQuery;
    const $table = $sample.find(".isxs-migration-sample-table");
    const $more = $sample.find(".isxs-migration-more").prop("disabled", true);
    if (!append) {
      $sample.find(".isxs-migration-sample-title").text(q.label);
      $table.empty().append(
        $("<thead>").append($("<tr>").append(sampleHead(q.kind).map((h) => $("<th>").text(h)))),
        $("<tbody>").append($("<tr>").append($("<td>").text(i18n.loading)))
      );
      $sample.prop("hidden", false);
    }
    $.post(cfg.ajaxUrl, { action: "isxs_migration_sample", nonce: cfg.nonce, run: q.run, kind: q.kind, after: q.after })
      .done((res) => {
        if (q !== sampleQuery) return; // another cell was clicked meanwhile
        if (!res || !res.success) {
          showToast((res && res.data && res.data.message) || i18n.loadFailed, true);
          return;
        }
        const $body = $table.find("tbody");
        if (!append) $body.empty();
        res.data.items.forEach((item) => $body.append($("<tr>").append(sampleCells(q.kind, item))));
        q.after = res.data.next_after;
        $more.prop("hidden", !res.data.more).prop("disabled", false);
      })
      .fail(() => showToast(i18n.loadFailed, true));
  };

  $("#isxs-migration-details-toggle").on("click", (e) => {
    const open = $details.prop("hidden");
    $details.prop("hidden", !open);
    $(e.currentTarget).attr("aria-expanded", open ? "true" : "false");
    if (open) loadRuns();
  });
  $details.on("click", ".isxs-linklike", (e) => {
    const d = $(e.currentTarget).data();
    sampleQuery = { run: d.run, kind: d.kind, after: 0, label: d.label };
    loadSample(false);
  });
  $details.on("click", ".isxs-migration-more", () => sampleQuery && loadSample(true));
  // After a clear (or a stopped one), the open panel would show rows that
  // no longer exist. Once per clear, not per step: it is a GROUP BY.
  $(document).on("isxs:migration-cleared", () => {
    if (!$details.prop("hidden")) loadRuns();
  });

})(jQuery);
