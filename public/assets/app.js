(function () {
  'use strict';

  var STORAGE_KEY = 'printerIpManager.theme';
  var validThemes = ['system', 'light', 'dark'];
  var root = document.documentElement;
  var mediaQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function readPreference() {
    try {
      var stored = window.localStorage.getItem(STORAGE_KEY);
      return validThemes.indexOf(stored) !== -1 ? stored : 'system';
    } catch (error) {
      return 'system';
    }
  }

  function applyTheme(preference) {
    var theme = preference === 'system'
      ? (mediaQuery && mediaQuery.matches ? 'dark' : 'light')
      : preference;

    root.setAttribute('data-theme', theme);
    root.setAttribute('data-theme-preference', preference);

    var themeColor = document.querySelector('meta[name="theme-color"]');
    if (themeColor) {
      themeColor.setAttribute('content', theme === 'dark' ? '#0d1421' : '#f3f6fb');
    }

    document.querySelectorAll('[data-theme-picker]').forEach(function (selector) {
      selector.value = preference;
    });
  }

  function savePreference(preference) {
    if (validThemes.indexOf(preference) === -1) {
      preference = 'system';
    }
    try {
      window.localStorage.setItem(STORAGE_KEY, preference);
    } catch (error) {
      // The preference still applies to the current page.
    }
    applyTheme(preference);
  }

  var currentPreference = readPreference();
  applyTheme(currentPreference);

  function textElement(tag, className, text) {
    var element = document.createElement(tag);
    if (className) element.className = className;
    element.textContent = text == null ? '' : String(text);
    return element;
  }

  function setButtonIcon(button, label) {
    var namespace = 'http://www.w3.org/2000/svg';
    var icon = document.createElementNS(namespace, 'svg');
    var path = document.createElementNS(namespace, 'path');
    icon.setAttribute('class', 'ui-icon button-icon');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('fill', 'none');
    icon.setAttribute('stroke', 'currentColor');
    icon.setAttribute('stroke-width', '1.8');
    icon.setAttribute('stroke-linecap', 'round');
    icon.setAttribute('stroke-linejoin', 'round');
    icon.setAttribute('aria-hidden', 'true');
    path.setAttribute('d', 'M8 7h12v14H8zM4 17V3h12v4M11 11h6m-6 4h6');
    icon.appendChild(path);
    button.replaceChildren(icon, document.createTextNode(label));
  }

  function setButtonLabel(button, label) {
    var icon = button.querySelector('.button-icon');
    button.replaceChildren();
    if (icon) button.appendChild(icon);
    button.appendChild(document.createTextNode(label));
  }

  function fallbackCopyText(text, referenceElement) {
    if (!document.body || typeof document.execCommand !== 'function') return false;
    var previousFocus = document.activeElement;
    var copyHost = null;

    // A native <dialog> traps focus inside its top layer. Appending the
    // temporary textarea to document.body puts it outside the open modal,
    // so focus()/select()/execCommand('copy') can silently fail in Chrome.
    // Keep the temporary control inside the same open dialog as the button.
    if (referenceElement && typeof referenceElement.closest === 'function') {
      var referenceDialog = referenceElement.closest('dialog');
      if (referenceDialog && referenceDialog.open) copyHost = referenceDialog;
    }
    if (!copyHost && previousFocus && typeof previousFocus.closest === 'function') {
      var activeDialog = previousFocus.closest('dialog');
      if (activeDialog && activeDialog.open) copyHost = activeDialog;
    }
    if (!copyHost && typeof document.querySelector === 'function') {
      copyHost = document.querySelector('dialog[open]');
    }
    if (!copyHost) copyHost = document.body;

    var textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', 'readonly');
    textarea.setAttribute('aria-hidden', 'true');
    textarea.style.position = 'fixed';
    textarea.style.left = '0';
    textarea.style.top = '0';
    textarea.style.width = '2px';
    textarea.style.height = '2px';
    textarea.style.padding = '0';
    textarea.style.border = '0';
    textarea.style.opacity = '0.01';
    copyHost.appendChild(textarea);
    textarea.focus();
    textarea.select();
    if (typeof textarea.setSelectionRange === 'function') {
      textarea.setSelectionRange(0, textarea.value.length);
    }
    var copied = false;
    try {
      copied = document.execCommand('copy') === true;
    } catch (error) {
      copied = false;
    }
    textarea.remove();
    if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    return copied;
  }

  function copyDiagnosticPayload(data, referenceElement) {
    var content = 'SMNP Printer — Datos completos del diagnóstico\n'
      + JSON.stringify(data, null, 2);

    // Prefer the modern Clipboard API in secure contexts. Do not start an
    // asynchronous clipboard write and a legacy execCommand copy at the same
    // time: browsers can reject the second operation after the first one has
    // consumed user activation. If the Promise is rejected, the caller renders
    // a selectable textarea and a separate retry button for a fresh click.
    if (window.isSecureContext && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        var writeResult = navigator.clipboard.writeText(content);
        if (writeResult && typeof writeResult.then === 'function') {
          return Promise.resolve(writeResult).then(function () {
            return {copied: true, content: content, method: 'clipboard-api'};
          }).catch(function (error) {
            return {
              copied: false,
              content: content,
              reason: error && error.message ? error.message : 'clipboard-write-rejected'
            };
          });
        }
        // The browser API contract requires a Promise. Treat an unexpected
        // synchronous return as unavailable and use the legacy path now.
      } catch (error) {
        // A synchronous SecurityError leaves this click's user activation
        // available, so it is safe to try the synchronous fallback immediately.
        var syncFallbackCopied = false;
        try { syncFallbackCopied = fallbackCopyText(content, referenceElement); } catch (fallbackError) { syncFallbackCopied = false; }
        return Promise.resolve({
          copied: syncFallbackCopied,
          content: content,
          method: syncFallbackCopied ? 'execCommand' : null,
          reason: syncFallbackCopied ? null : (error && error.message ? error.message : 'clipboard-write-threw')
        });
      }
    }

    // HTTP deployments and browsers without Clipboard API use the legacy
    // synchronous path while the user click is still active.
    var legacyCopied = false;
    try { legacyCopied = fallbackCopyText(content, referenceElement); } catch (error) { legacyCopied = false; }
    return Promise.resolve({
      copied: legacyCopied,
      content: content,
      method: legacyCopied ? 'execCommand' : null,
      reason: legacyCopied ? null : 'no-clipboard-method-succeeded'
    });
  }


  function showManualCopyFallback(target, content, primaryButton, copyStatus) {
    var previous = target.querySelector('.diag-copy-fallback');
    if (previous) previous.remove();

    var panel = document.createElement('div');
    panel.className = 'diag-copy-fallback';
    panel.appendChild(textElement('strong', '', 'El navegador no permitió copiar automáticamente.'));
    panel.appendChild(textElement('p', '', 'Pulsa «Copiar texto»; si el navegador también lo bloquea, el contenido quedará seleccionado para usar Ctrl+C.'));
    var textarea = document.createElement('textarea');
    textarea.className = 'diag-copy-fallback-text';
    textarea.readOnly = true;
    textarea.setAttribute('aria-label', 'Datos completos del diagnóstico para copiar manualmente');
    textarea.rows = 10;
    textarea.value = content;
    panel.appendChild(textarea);

    var retryButton = textElement('button', 'button small secondary diag-copy-retry', 'Copiar texto');
    setButtonIcon(retryButton, 'Copiar texto');
    retryButton.type = 'button';
    retryButton.addEventListener('click', function () {
      var copied = false;
      try { copied = fallbackCopyText(content, retryButton); } catch (error) { copied = false; }
      if (copied) {
        if (primaryButton) setButtonLabel(primaryButton, 'Datos copiados');
        if (copyStatus) copyStatus.textContent = 'Se copiaron todos los datos del diagnóstico.';
        panel.remove();
      } else {
        textarea.focus();
        textarea.select();
        if (typeof textarea.setSelectionRange === 'function') {
          textarea.setSelectionRange(0, textarea.value.length);
        }
        if (copyStatus) copyStatus.textContent = 'El portapapeles está bloqueado. El diagnóstico está seleccionado; presiona Ctrl+C.';
      }
    });
    panel.appendChild(retryButton);
    target.appendChild(panel);
    textarea.focus();
    textarea.select();
    if (typeof textarea.setSelectionRange === 'function') {
      textarea.setSelectionRange(0, textarea.value.length);
    }
  }

  function appendDiagnostic(target, data) {
    target.replaceChildren();
    if (!data || typeof data !== 'object') {
      target.appendChild(textElement('div', 'empty-diagnostic', 'El servidor devolvió una respuesta no válida.'));
      return;
    }

    var heading = document.createElement('div');
    heading.className = 'diag-result-heading';
    heading.appendChild(textElement('strong', '', data.title || 'Resultado del diagnóstico'));
    var badge = textElement('span', 'status ' + (data.success ? 'active' : 'inactive'), data.success ? 'Correcto' : 'Revisar');
    heading.appendChild(badge);
    var copyButton = textElement('button', 'button small secondary diag-copy-button', 'Copiar todos los datos');
    setButtonIcon(copyButton, 'Copiar todos los datos');
    copyButton.type = 'button';
    var copyStatus = textElement('span', 'diag-copy-status', '');
    copyStatus.setAttribute('role', 'status');
    copyStatus.setAttribute('aria-live', 'polite');
    copyButton.addEventListener('click', function () {
      setButtonLabel(copyButton, 'Copiando…');
      copyStatus.textContent = '';
      var oldFallback = target.querySelector('.diag-copy-fallback');
      if (oldFallback) oldFallback.remove();
      var copyTask = copyDiagnosticPayload(data, copyButton);
      copyButton.disabled = true;
      copyTask.then(function (result) {
        if (result.copied) {
          setButtonLabel(copyButton, 'Datos copiados');
          copyStatus.textContent = 'Se copiaron todos los datos del diagnóstico.';
        } else {
          setButtonLabel(copyButton, 'Seleccionar datos');
          copyStatus.textContent = 'El navegador no permitió copiar automáticamente. Puedes copiar el texto seleccionado abajo.';
          showManualCopyFallback(target, result.content, copyButton, copyStatus);
        }
      }).catch(function () {
        setButtonLabel(copyButton, 'Seleccionar datos');
        copyStatus.textContent = 'No fue posible acceder al portapapeles. Se muestra una copia manual abajo.';
        showManualCopyFallback(target, 'SMNP Printer — Datos completos del diagnóstico\n' + JSON.stringify(data, null, 2), copyButton, copyStatus);
      }).finally(function () {
        copyButton.disabled = false;
      });
    });
    heading.appendChild(copyButton);
    heading.appendChild(copyStatus);
    target.appendChild(heading);
    target.appendChild(textElement('p', 'diag-result-summary', data.summary || ''));

    var checks = Array.isArray(data.checks) ? data.checks : [];
    if (checks.length) {
      var list = document.createElement('ul');
      list.className = 'diag-check-list';
      checks.forEach(function (check) {
        var item = document.createElement('li');
        item.className = 'diag-check ' + (['ok', 'warning', 'error'].indexOf(check.status) !== -1 ? check.status : '');
        item.appendChild(textElement('span', 'diag-check-dot', ''));
        var content = document.createElement('div');
        content.appendChild(textElement('strong', '', check.label || 'Comprobación'));
        content.appendChild(textElement('span', '', check.message || ''));
        item.appendChild(content);
        list.appendChild(item);
      });
      target.appendChild(list);
    }

    var consumables = Array.isArray(data.consumables)
      ? data.consumables
      : (Array.isArray(data.toners) ? data.toners : []);
    if (data.counter || consumables.length || data.glpi_printer_id) {
      var syncPanel = document.createElement('section');
      syncPanel.className = 'diag-device';
      syncPanel.appendChild(textElement('h3', '', 'Resultado de sincronización GLPI'));
      var syncDetails = document.createElement('dl');
      if (data.serial) {
        syncDetails.appendChild(textElement('dt', '', 'Serie verificada'));
        syncDetails.appendChild(textElement('dd', '', data.serial));
      } else if (data.identity_type === 'uuid_mac' && data.identity_value) {
        syncDetails.appendChild(textElement('dt', '', 'MAC SNMP ↔ UUID GLPI verificados'));
        syncDetails.appendChild(textElement('dd', '', data.identity_value));
      }
      if (data.glpi_printer_id) {
        syncDetails.appendChild(textElement('dt', '', 'Impresora GLPI'));
        syncDetails.appendChild(textElement('dd', '', '#' + data.glpi_printer_id));
      }
      if (data.counter) {
        syncDetails.appendChild(textElement('dt', '', 'Contador actual'));
        syncDetails.appendChild(textElement('dd', '', data.counter.sent_value !== undefined
          ? String(data.counter.sent_value) + (data.counter.unit_label ? ' ' + data.counter.unit_label : '')
            + (data.counter.metric ? ' · origen ' + data.counter.metric : '')
            + ' · ' + (data.counter.status || 'enviado')
          : (data.counter.reason || data.counter.status || 'Sin cambios')));
      }
      consumables.forEach(function (consumable) {
        var label = consumable.description || consumable.property || 'Consumible';
        syncDetails.appendChild(textElement('dt', '', 'Consumible · ' + label));
        syncDetails.appendChild(textElement('dd', '', consumable.sent_value !== undefined
          ? String(consumable.sent_value) + '% · ' + (consumable.property || '') + ' · ' + (consumable.status || 'enviado')
          : (consumable.reason || consumable.status || 'Sin cambios')));
      });
      (Array.isArray(data.catalog) ? data.catalog : []).forEach(function (item) {
        syncDetails.appendChild(textElement('dt', '', 'Modelo de tóner · ' + (item.name || item.reference || 'Referencia')));
        var catalogValue = (item.reference || '') + (item.color ? ' · ' + item.color : '') + ' · ' + (item.status || 'revisado');
        if (item.catalog_reference && item.catalog_reference !== item.reference) catalogValue += ' · SKU ' + item.catalog_reference;
        if (item.cartridge_item_id) catalogValue += ' · CartridgeItem #' + item.cartridge_item_id;
        if (item.reason) catalogValue += ' · ' + item.reason;
        syncDetails.appendChild(textElement('dd', '', catalogValue));
      });
      if (data.sync_at) {
        syncDetails.appendChild(textElement('dt', '', 'Fecha de sincronización'));
        syncDetails.appendChild(textElement('dd', '', data.sync_at));
      }
      syncPanel.appendChild(syncDetails);
      target.appendChild(syncPanel);
    }

    if (data.device && typeof data.device === 'object' && Object.keys(data.device).length) {
      var devicePanel = document.createElement('section');
      devicePanel.className = 'diag-device';
      devicePanel.appendChild(textElement('h3', '', 'Información detectada'));
      var definitions = document.createElement('dl');
      var labels = {
        printer_name: 'Registro', ip_address: 'Dirección IP', hostname: 'Nombre de red',
        description: 'Descripción', object_id: 'Object ID', serial: 'Número de serie',
        snmp_printer_name: 'Nombre de impresora (Printer-MIB)',
        life_counters: 'Contador acumulado'
      };
      Object.keys(labels).forEach(function (key) {
        if (data.device[key] === null || data.device[key] === undefined || data.device[key] === '') return;
        definitions.appendChild(textElement('dt', '', labels[key]));
        definitions.appendChild(textElement('dd', '', Array.isArray(data.device[key]) ? data.device[key].join(', ') : data.device[key]));
      });
      devicePanel.appendChild(definitions);
      if (Array.isArray(data.device.counter_details) && data.device.counter_details.length) {
        var counterDetails = document.createElement('details');
        counterDetails.className = 'diag-supply-details';
        counterDetails.appendChild(textElement('summary', '', 'Detalle del contador Printer-MIB'));
        var counterList = document.createElement('dl');
        data.device.counter_details.forEach(function (counter) {
          counterList.appendChild(textElement('dt', '', 'Índice ' + counter.index));
          counterList.appendChild(textElement('dd', '', String(counter.value) + ' ' + counter.unit_label + ' · OID ' + counter.value_oid + ' · unidad OID ' + counter.unit_oid));
        });
        counterDetails.appendChild(counterList);
        devicePanel.appendChild(counterDetails);
      }
      if (data.device.current_counter && typeof data.device.current_counter === 'object') {
        var currentCounter = data.device.current_counter;
        var currentCounterDetails = document.createElement('details');
        currentCounterDetails.className = 'diag-supply-details';
        currentCounterDetails.open = true;
        currentCounterDetails.appendChild(textElement('summary', '', 'Contador actual propuesto para la ficha GLPI'));
        var currentCounterList = document.createElement('dl');
        currentCounterList.appendChild(textElement('dt', '', currentCounter.display_label || 'Contador actual'));
        currentCounterList.appendChild(textElement('dd', '', currentCounter.value === null || currentCounter.value === undefined
          ? 'No disponible' : String(currentCounter.value) + ' ' + (currentCounter.unit_label || '')));
        currentCounterList.appendChild(textElement('dt', '', 'Origen del valor'));
        currentCounterList.appendChild(textElement('dd', '', currentCounter.metric || currentCounter.source || 'No disponible'));
        if (currentCounter.reason) {
          currentCounterList.appendChild(textElement('dt', '', 'Interpretación'));
          currentCounterList.appendChild(textElement('dd', '', currentCounter.reason));
        }
        currentCounterDetails.appendChild(currentCounterList);
        devicePanel.appendChild(currentCounterDetails);
      }
      if (data.device.brother_label_status && typeof data.device.brother_label_status === 'object') {
        var brotherStatus = data.device.brother_label_status;
        var brotherDetails = document.createElement('details');
        brotherDetails.className = 'diag-supply-details';
        brotherDetails.open = true;
        brotherDetails.appendChild(textElement('summary', '', 'Estado del medio Brother'));
        var brotherList = document.createElement('dl');
        if (brotherStatus.available) {
          brotherList.appendChild(textElement('dt', '', 'Modelo detectado'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.model || ('Código ' + brotherStatus.model_code)));
          brotherList.appendChild(textElement('dt', '', 'Medio instalado'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.media_label || 'No identificado'));
          brotherList.appendChild(textElement('dt', '', 'Presencia de medio'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.media_present === true
            ? 'Medio presente' : (brotherStatus.media_present === false ? 'Sin medio' : 'No determinado')));
          brotherList.appendChild(textElement('dt', '', 'Estado de la impresora'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.status_label || 'No disponible'));
          brotherList.appendChild(textElement('dt', '', 'Estado general'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.state === 'ok' ? 'Sin errores reportados' : 'Revisar estado o medio'));
          if (brotherStatus.media_width_code !== null && brotherStatus.media_width_code !== undefined) {
            brotherList.appendChild(textElement('dt', '', 'Código de ancho de medio'));
            brotherList.appendChild(textElement('dd', '', String(brotherStatus.media_width_code)));
          }
          if (Array.isArray(brotherStatus.errors) && brotherStatus.errors.length) {
            brotherList.appendChild(textElement('dt', '', 'Errores detectados'));
            brotherList.appendChild(textElement('dd', '', brotherStatus.errors.join('; ')));
          }
          brotherList.appendChild(textElement('dt', '', 'Nivel / rollo restante'));
          brotherList.appendChild(textElement('dd', '', 'No publicado por este OID; no se calcula porcentaje ni cantidad restante.'));
          brotherList.appendChild(textElement('dt', '', 'OID'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.oid || 'No disponible'));
          brotherList.appendChild(textElement('dt', '', 'Respuesta hexadecimal'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.raw_hex || 'No disponible'));
          brotherList.appendChild(textElement('dt', '', 'Interpretación'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.interpretation || 'Estado de medio Brother; no representa un porcentaje.'));
        } else {
          brotherList.appendChild(textElement('dt', '', 'Disponibilidad'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.reason || 'El estado propietario Brother no está disponible.'));
          brotherList.appendChild(textElement('dt', '', 'OID'));
          brotherList.appendChild(textElement('dd', '', brotherStatus.oid || 'No disponible'));
        }
        brotherDetails.appendChild(brotherList);
        devicePanel.appendChild(brotherDetails);
      }
      if (Array.isArray(data.device.ignored_printer_mib_supply_rows) && data.device.ignored_printer_mib_supply_rows.length) {
        var ignoredSupplyDetails = document.createElement('details');
        ignoredSupplyDetails.className = 'diag-supply-details';
        ignoredSupplyDetails.appendChild(textElement('summary', '', 'Filas Printer-MIB omitidas (no son cartuchos cuantificables)'));
        var ignoredSupplyList = document.createElement('dl');
        data.device.ignored_printer_mib_supply_rows.forEach(function (row) {
          ignoredSupplyList.appendChild(textElement('dt', '', row.description || 'Fila ignorada'));
          ignoredSupplyList.appendChild(textElement('dd', '', 'Índice ' + (row.index || '?')
            + ' · clase ' + (row.class === null || row.class === undefined ? 'no publicada' : row.class)
            + ' · tipo ' + (row.type === null || row.type === undefined ? 'no publicado' : row.type)
            + ' · unidad ' + (row.unit === null || row.unit === undefined ? 'no publicada' : row.unit)
            + ' · nivel ' + (row.level === null || row.level === undefined ? 'no publicado' : row.level)
            + ' · capacidad ' + (row.max_capacity === null || row.max_capacity === undefined ? 'no publicada' : row.max_capacity)));
          ignoredSupplyList.appendChild(textElement('dd', '', row.reason || 'Fila excluida de la sincronización de consumibles.'));
        });
        ignoredSupplyDetails.appendChild(ignoredSupplyList);
        devicePanel.appendChild(ignoredSupplyDetails);
      }
      if (data.device.lexmark && typeof data.device.lexmark === 'object') {
        var lexmark = data.device.lexmark;
        var lexmarkDetails = document.createElement('details');
        lexmarkDetails.className = 'diag-supply-details';
        lexmarkDetails.appendChild(textElement('summary', '', 'Detalles de Lexmark Private MIB · solo lectura'));
        var lexmarkList = document.createElement('dl');
        lexmarkList.appendChild(textElement('dt', '', 'MIB y permisos'));
        lexmarkList.appendChild(textElement('dd', '', String(lexmark.mib_name || 'LEXMARK-PVT-MIB')
          + ' · ' + (lexmark.read_only ? 'solo GET/WALK; no se ejecutan SET' : 'modo no confirmado')));

        var lexmarkCounters = lexmark.counters && typeof lexmark.counters === 'object' ? lexmark.counters : {};
        Object.keys(lexmarkCounters).forEach(function (key) {
          var counter = lexmarkCounters[key] || {};
          lexmarkList.appendChild(textElement('dt', '', counter.label || key));
          lexmarkList.appendChild(textElement('dd', '', (counter.value === null || counter.value === undefined
            ? 'No publicado' : String(counter.value)) + (counter.oid ? ' · OID ' + counter.oid : '')));
        });

        var lexmarkInfo = Array.isArray(lexmark.printer_info) ? lexmark.printer_info : [];
        lexmarkInfo.forEach(function (info) {
          lexmarkList.appendChild(textElement('dt', '', 'Impresora adjunta · índice ' + String(info.index || '?')));
          lexmarkList.appendChild(textElement('dd', '', [
            info.name ? 'Nombre ' + info.name : null,
            info.peripheral_id ? 'IEEE 1284 ' + info.peripheral_id : null,
            info.firmware_revision ? 'Revisión ' + info.firmware_revision : null,
            info.serial ? 'Serie privada informativa ' + info.serial : null
          ].filter(Boolean).join(' · ') || 'Sin datos adicionales'));
        });

        var lexmarkStatuses = Array.isArray(lexmark.status) ? lexmark.status : [];
        lexmarkStatuses.forEach(function (row) {
          (Array.isArray(row.values) ? row.values : []).forEach(function (status) {
            lexmarkList.appendChild(textElement('dt', '', status.label || status.key));
            lexmarkList.appendChild(textElement('dd', '', String(status.display || 'No publicado')
              + (status.oid ? ' · OID ' + status.oid : '')));
          });
        });

        var lexmarkAdapter = lexmark.adapter && typeof lexmark.adapter === 'object' ? lexmark.adapter : {};
        Object.keys(lexmarkAdapter).forEach(function (key) {
          var value = lexmarkAdapter[key] || {};
          if (value.value === null || value.value === undefined || value.value === '') return;
          lexmarkList.appendChild(textElement('dt', '', value.label || key));
          lexmarkList.appendChild(textElement('dd', '', String(value.value) + (value.oid ? ' · OID ' + value.oid : '')));
        });

        var lexmarkErrors = lexmark.errors && typeof lexmark.errors === 'object' ? lexmark.errors : {};
        Object.keys(lexmarkErrors).forEach(function (key) {
          var error = lexmarkErrors[key] || {};
          lexmarkList.appendChild(textElement('dt', '', 'OID no disponible · ' + key));
          lexmarkList.appendChild(textElement('dd', '', error.message || 'El firmware no publicó este objeto.'));
        });
        (Array.isArray(lexmark.notes) ? lexmark.notes : []).forEach(function (note) {
          lexmarkList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          lexmarkList.appendChild(textElement('dd', '', note));
        });
        lexmarkDetails.appendChild(lexmarkList);
        devicePanel.appendChild(lexmarkDetails);
      }
      if (data.device.hp_private && typeof data.device.hp_private === 'object') {
        var hpPrivate = data.device.hp_private;
        var hpDetails = document.createElement('details');
        hpDetails.className = 'diag-supply-details';
        hpDetails.appendChild(textElement('summary', '', 'Detalles HP LaserJet Common MIB · solo lectura'));
        var hpList = document.createElement('dl');
        var hpScalars = hpPrivate.scalars && typeof hpPrivate.scalars === 'object' ? hpPrivate.scalars : {};
        Object.keys(hpScalars).forEach(function (key) {
          var item = hpScalars[key] || {};
          hpList.appendChild(textElement('dt', '', item.label || key));
          hpList.appendChild(textElement('dd', '', (item.value === null || item.value === undefined ? 'No publicado' : String(item.value))
            + (item.oid ? ' · OID ' + item.oid : '')));
        });
        var hpCounterRows = Array.isArray(hpPrivate.page_counters) ? hpPrivate.page_counters : [];
        hpCounterRows.forEach(function (row) {
          var parts = (Array.isArray(row.values) ? row.values : []).map(function (item) {
            return (item.label || item.key) + ': ' + (item.value === null || item.value === undefined ? 'No publicado' : String(item.value));
          });
          hpList.appendChild(textElement('dt', '', 'Contadores HP por índice ' + String(row.index || '?')));
          hpList.appendChild(textElement('dd', '', parts.join(' · ') || 'Sin valores'));
        });
        var hpScanner = hpPrivate.scanner && typeof hpPrivate.scanner === 'object' ? hpPrivate.scanner : {};
        Object.keys(hpScanner).forEach(function (key) {
          var item = hpScanner[key];
          if (key === 'page_counter_rows') {
            if (item && typeof item === 'object') {
              Object.keys(item).forEach(function (index) {
                var values = item[index] || {};
                hpList.appendChild(textElement('dt', '', 'Contadores de escáner · índice ' + index));
                hpList.appendChild(textElement('dd', '', Object.keys(values).map(function (column) { return column + ': ' + values[column]; }).join(' · ')));
              });
            }
            return;
          }
          if (!item || typeof item !== 'object') return;
          var rows = Array.isArray(item.rows) ? item.rows : [];
          rows.forEach(function (row) {
            hpList.appendChild(textElement('dt', '', item.label || key));
            hpList.appendChild(textElement('dd', '', 'Índice ' + String(row.index || '?') + ' · ' + String(row.value ?? 'No publicado')
              + (item.oid ? ' · OID ' + item.oid : '')));
          });
        });
        var hpSupplies = hpPrivate.supplies && typeof hpPrivate.supplies === 'object' ? hpPrivate.supplies : {};
        Object.keys(hpSupplies).forEach(function (key) {
          var item = hpSupplies[key] || {};
          (Array.isArray(item.rows) ? item.rows : []).forEach(function (row) {
            hpList.appendChild(textElement('dt', '', item.label || key));
            hpList.appendChild(textElement('dd', '', 'Índice ' + String(row.index || '?') + ' · ' + String(row.value ?? 'No publicado')
              + (item.oid ? ' · OID ' + item.oid : '')));
          });
        });
        var hpErrors = hpPrivate.errors && typeof hpPrivate.errors === 'object' ? hpPrivate.errors : {};
        Object.keys(hpErrors).forEach(function (key) {
          var error = hpErrors[key];
          if (error && typeof error === 'object' && error.message) {
            hpList.appendChild(textElement('dt', '', 'OID no disponible · ' + key));
            hpList.appendChild(textElement('dd', '', error.message + (error.oid ? ' · OID ' + error.oid : '')));
          } else if (error && typeof error === 'object') {
            Object.keys(error).forEach(function (column) {
              var nested = error[column] || {};
              hpList.appendChild(textElement('dt', '', 'Tabla no disponible · ' + key + ' / ' + column));
              hpList.appendChild(textElement('dd', '', nested.message || 'No publicado' + (nested.oid ? ' · OID ' + nested.oid : '')));
            });
          }
        });
        (Array.isArray(hpPrivate.notes) ? hpPrivate.notes : []).forEach(function (note) {
          hpList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          hpList.appendChild(textElement('dd', '', note));
        });
        hpDetails.appendChild(hpList);
        devicePanel.appendChild(hpDetails);
      }
      if (data.device.samsung_private && typeof data.device.samsung_private === 'object') {
        var samsungPrivate = data.device.samsung_private;
        var samsungDetails = document.createElement('details');
        samsungDetails.className = 'diag-supply-details';
        samsungDetails.appendChild(textElement('summary', '', 'Detalles SAMSUNG-PRINTER-EXT-MIB · solo lectura'));
        var samsungList = document.createElement('dl');
        var samsungComponents = samsungPrivate.component_counters && typeof samsungPrivate.component_counters === 'object'
          ? samsungPrivate.component_counters : {};
        Object.keys(samsungComponents).forEach(function (key) {
          var item = samsungComponents[key] || {};
          samsungList.appendChild(textElement('dt', '', item.label || key));
          samsungList.appendChild(textElement('dd', '', item.value === null || item.value === undefined ? 'No publicado'
            : String(item.value) + ' · contador acumulado de componente' + (item.oid ? ' · OID ' + item.oid : '')));
        });
        (Array.isArray(samsungPrivate.counter_rows) ? samsungPrivate.counter_rows : []).forEach(function (row) {
          var values = Array.isArray(row.values) ? row.values : [];
          samsungList.appendChild(textElement('dt', '', 'scmPrtCountTable · índice ' + String(row.index || '?')));
          samsungList.appendChild(textElement('dd', '', values.map(function (item) {
            return item.key + ': ' + (item.value === null || item.value === undefined ? 'No publicado' : String(item.value));
          }).join(' · ') || 'Sin valores'));
        });
        var samsungErrors = samsungPrivate.errors && typeof samsungPrivate.errors === 'object' ? samsungPrivate.errors : {};
        Object.keys(samsungErrors).forEach(function (key) {
          var error = samsungErrors[key];
          if (error && error.message) {
            samsungList.appendChild(textElement('dt', '', 'OID no disponible · ' + key));
            samsungList.appendChild(textElement('dd', '', error.message + (error.oid ? ' · OID ' + error.oid : '')));
          } else if (error && typeof error === 'object') {
            Object.keys(error).forEach(function (column) {
              var nested = error[column] || {};
              samsungList.appendChild(textElement('dt', '', 'Tabla no disponible · ' + key + ' / ' + column));
              samsungList.appendChild(textElement('dd', '', nested.message || 'No publicado'));
            });
          }
        });
        (Array.isArray(samsungPrivate.notes) ? samsungPrivate.notes : []).forEach(function (note) {
          samsungList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          samsungList.appendChild(textElement('dd', '', note));
        });
        samsungDetails.appendChild(samsungList);
        devicePanel.appendChild(samsungDetails);
      }
      if (data.device.xerox_private && typeof data.device.xerox_private === 'object') {
        var xeroxPrivate = data.device.xerox_private;
        var xeroxDetails = document.createElement('details');
        xeroxDetails.className = 'diag-supply-details';
        xeroxDetails.appendChild(textElement('summary', '', 'Detalles Xerox Host Resources / Printer MIB · solo lectura'));
        var xeroxList = document.createElement('dl');
        var xeroxSupport = xeroxPrivate.printer_mib_group_support || {};
        xeroxList.appendChild(textElement('dt', '', 'Máscara de soporte Printer-MIB Xerox'));
        xeroxList.appendChild(textElement('dd', '', String(xeroxSupport.value ?? 'No publicado')
          + (xeroxSupport.oid ? ' · OID ' + xeroxSupport.oid : '')));
        var xeroxTables = xeroxPrivate.tables && typeof xeroxPrivate.tables === 'object' ? xeroxPrivate.tables : {};
        Object.keys(xeroxTables).forEach(function (key) {
          var table = xeroxTables[key] || {};
          (Array.isArray(table.rows) ? table.rows : []).forEach(function (row) {
            var values = row.values && typeof row.values === 'object' ? row.values : {};
            xeroxList.appendChild(textElement('dt', '', (table.label || key) + ' · índice ' + String(row.index || '?')));
            xeroxList.appendChild(textElement('dd', '', Object.keys(values).map(function (field) {
              return field + ': ' + (values[field] === null || values[field] === undefined ? 'No publicado' : String(values[field]));
            }).join(' · ') || 'Sin valores'));
          });
        });
        var xeroxErrors = xeroxPrivate.errors && typeof xeroxPrivate.errors === 'object' ? xeroxPrivate.errors : {};
        Object.keys(xeroxErrors).forEach(function (key) {
          var error = xeroxErrors[key];
          if (error && error.message) {
            xeroxList.appendChild(textElement('dt', '', 'OID no disponible · ' + key));
            xeroxList.appendChild(textElement('dd', '', error.message + (error.oid ? ' · OID ' + error.oid : '')));
          } else if (error && typeof error === 'object') {
            Object.keys(error).forEach(function (column) {
              var nested = error[column] || {};
              xeroxList.appendChild(textElement('dt', '', 'Tabla no disponible · ' + key + ' / ' + column));
              xeroxList.appendChild(textElement('dd', '', nested.message || 'No publicado'));
            });
          }
        });
        (Array.isArray(xeroxPrivate.notes) ? xeroxPrivate.notes : []).forEach(function (note) {
          xeroxList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          xeroxList.appendChild(textElement('dd', '', note));
        });
        xeroxDetails.appendChild(xeroxList);
        devicePanel.appendChild(xeroxDetails);
      }

      var vendorPrivatePanels = [
        { key: 'canon_private', title: 'Canon private MIB / tablas de contadores' },
        { key: 'kyocera_private', title: 'KYOCERA-Private-MIB' },
        { key: 'ricoh_private', title: 'RicohPrivateMIB' },
        { key: 'konica_private', title: 'Konica Minolta private counters' },
        { key: 'brother_private', title: 'BROTHER-MIB' },
        { key: 'pantum_private', title: 'Pantum printer MIB' },
        { key: 'sharp_private', title: 'SHARP-PRINTER-MIB / private counters' },
        { key: 'epson_private', title: 'Epson · standard MIB profile' },
        { key: 'oki_private', title: 'OKIDATA-MIB' }
      ];
      vendorPrivatePanels.forEach(function (panel) {
        var vendorData = data.device[panel.key];
        if (!vendorData || typeof vendorData !== 'object') return;
        var vendorDetails = document.createElement('details');
        vendorDetails.className = 'diag-supply-details';
        vendorDetails.appendChild(textElement('summary', '', (vendorData.mib_name || panel.title) + ' · solo lectura'));
        var vendorList = document.createElement('dl');
        var sections = Array.isArray(vendorData.sections) ? vendorData.sections : [];
        sections.forEach(function (section) {
          var rows = Array.isArray(section.rows) ? section.rows : [];
          rows.forEach(function (row) {
            vendorList.appendChild(textElement('dt', '', row.label || section.label || 'Dato del fabricante'));
            var displayValue = row.value === null || row.value === undefined || row.value === ''
              ? 'No publicado' : String(row.value);
            if (row.oid) displayValue += ' · OID ' + row.oid;
            vendorList.appendChild(textElement('dd', '', displayValue));
          });
        });
        if (sections.length === 0 || sections.every(function (section) { return !Array.isArray(section.rows) || section.rows.length === 0; })) {
          vendorList.appendChild(textElement('dt', '', 'Resultado'));
          vendorList.appendChild(textElement('dd', '', 'El equipo se identificó por fabricante, pero no publicó filas de las tablas consultadas.'));
        }
        var vendorErrors = vendorData.errors && typeof vendorData.errors === 'object' ? vendorData.errors : {};
        Object.keys(vendorErrors).forEach(function (key) {
          var error = vendorErrors[key] || {};
          vendorList.appendChild(textElement('dt', '', 'OID no disponible · ' + key));
          vendorList.appendChild(textElement('dd', '', (error.message || 'No publicado o no soportado')
            + (error.oid ? ' · OID ' + error.oid : '')));
        });
        (Array.isArray(vendorData.notes) ? vendorData.notes : []).forEach(function (note) {
          vendorList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          vendorList.appendChild(textElement('dd', '', note));
        });
        vendorDetails.appendChild(vendorList);
        devicePanel.appendChild(vendorDetails);
      });

      if (data.device.zebra && typeof data.device.zebra === 'object') {
        var zebraDetails = document.createElement('details');
        zebraDetails.className = 'diag-supply-details';
        zebraDetails.appendChild(textElement('summary', '', 'Detalles de Zebra enterprise MIB'));
        var zebraList = document.createElement('dl');
        var zebraObjects = data.device.zebra.objects && typeof data.device.zebra.objects === 'object'
          ? data.device.zebra.objects : {};
        Object.keys(zebraObjects).forEach(function (key) {
          var object = zebraObjects[key] || {};
          zebraList.appendChild(textElement('dt', '', object.label || key));
          var value = object.value === null || object.value === undefined || object.value === ''
            ? 'No publicado' : String(object.value);
          value += object.oid ? ' · OID ' + object.oid : '';
          if (object.error && object.error.message) value += ' · ' + object.error.message;
          zebraList.appendChild(textElement('dd', '', value));
        });
        (Array.isArray(data.device.zebra.loaded_media) ? data.device.zebra.loaded_media : []).forEach(function (media) {
          zebraList.appendChild(textElement('dt', '', 'Medio de etiquetas cargado · índice ' + media.index));
          var mediaValue = [
            media.part_number ? 'parte ' + media.part_number : null,
            media.serial ? 'serie ' + media.serial : null,
            media.labels_remaining !== null && media.labels_remaining !== undefined ? media.labels_remaining + ' etiquetas restantes' : null,
            media.total_labels !== null && media.total_labels !== undefined ? media.total_labels + ' etiquetas iniciales' : null,
            media.remaining_percentage !== null && media.remaining_percentage !== undefined ? media.remaining_percentage + '% restante' : null
          ].filter(Boolean).join(' · ');
          zebraList.appendChild(textElement('dd', '', mediaValue || 'Datos del medio incompletos'));
        });
        var mediaErrors = data.device.zebra.media_errors && typeof data.device.zebra.media_errors === 'object'
          ? data.device.zebra.media_errors : {};
        Object.keys(mediaErrors).forEach(function (field) {
          var error = mediaErrors[field] || {};
          zebraList.appendChild(textElement('dt', '', 'Error de tabla de medios · ' + field));
          zebraList.appendChild(textElement('dd', '', error.message || 'La tabla no publicó este objeto.'));
        });
        (Array.isArray(data.device.zebra.notes) ? data.device.zebra.notes : []).forEach(function (note) {
          zebraList.appendChild(textElement('dt', '', 'Nota de interpretación'));
          zebraList.appendChild(textElement('dd', '', note));
        });
        zebraDetails.appendChild(zebraList);
        devicePanel.appendChild(zebraDetails);
      }
      target.appendChild(devicePanel);
    }

    if (data.device && data.device.network && typeof data.device.network === 'object') {
      var network = data.device.network;
      var networkPanel = document.createElement('section');
      networkPanel.className = 'diag-device';
      networkPanel.appendChild(textElement('h3', '', 'Interfaces de red · MAC e IP'));
      var networkList = document.createElement('dl');
      networkList.appendChild(textElement('dt', '', 'Origen SNMP'));
      networkList.appendChild(textElement('dd', '', network.source || 'MIB estándar'));
      networkList.appendChild(textElement('dt', '', 'IP configurada en SMNP Printer'));
      networkList.appendChild(textElement('dd', '', network.configured_ip || data.device.ip_address || 'No disponible'));
      networkList.appendChild(textElement('dt', '', 'Estado de identificación MAC'));
      networkList.appendChild(textElement('dd', '', network.identity_mac_status || 'No disponible'));
      if (network.identity_mac) {
        var identityInterface = network.identity_interface || {};
        networkList.appendChild(textElement('dt', '', 'MAC de interfaz · alternativa UUID si falta número de serie'));
        networkList.appendChild(textElement('dd', '', network.identity_mac + ' · '
          + (identityInterface.description || identityInterface.type_label || ('ifIndex ' + (identityInterface.index || '?')))
          + ' · IP ' + (identityInterface.ip_address || network.configured_ip || 'no disponible')));
      } else {
        networkList.appendChild(textElement('dt', '', 'MAC para identificación GLPI'));
        networkList.appendChild(textElement('dd', '', 'No se seleccionó una MAC. Se requiere una única interfaz con IP exacta y una dirección MAC válida.'));
      }
      var interfaces = Array.isArray(network.network_interfaces) ? network.network_interfaces : [];
      interfaces.forEach(function (networkInterface) {
        var label = networkInterface.description || networkInterface.type_label || ('Interfaz ' + (networkInterface.index || '?'));
        var values = [
          networkInterface.ip_address || 'IP no publicada',
          networkInterface.netmask ? 'máscara ' + networkInterface.netmask : null,
          networkInterface.mac_address || 'MAC no publicada',
          'ifIndex ' + (networkInterface.index || '?')
        ].filter(Boolean).join(' · ');
        networkList.appendChild(textElement('dt', '', label));
        networkList.appendChild(textElement('dd', '', values));
      });
      var networkErrors = network.network_errors && typeof network.network_errors === 'object' ? network.network_errors : {};
      Object.keys(networkErrors).forEach(function (field) {
        var error = networkErrors[field] || {};
        networkList.appendChild(textElement('dt', '', 'Error SNMP · ' + field));
        networkList.appendChild(textElement('dd', '', error.message || 'El firmware no publicó esta columna.'));
      });
      networkPanel.appendChild(networkList);
      target.appendChild(networkPanel);
    }

    if (Array.isArray(data.supplies) && data.supplies.length) {
      var suppliesPanel = document.createElement('section');
      suppliesPanel.className = 'diag-supplies';
      suppliesPanel.appendChild(textElement('h3', '', 'Consumibles detectados'));
      var suppliesList = document.createElement('div');
      suppliesList.className = 'diag-supplies-list';
      data.supplies.forEach(function (supply) {
        var row = document.createElement('div');
        row.className = 'diag-supply';
        var supplyLabel = supply.description || 'Consumible';
        if (supply.colorant) supplyLabel += ' · ' + supply.colorant;
        row.appendChild(textElement('span', '', supplyLabel));
        var value = supply.percentage === null || supply.percentage === undefined
          ? (supply.level_status || 'Nivel no cuantificable')
          : String(supply.percentage) + '% · ' + (supply.percentage_method === 'reported' ? 'SNMP' : 'calculado');
        row.appendChild(textElement('strong', '', value));

        var manufacturerNote = supply.manufacturer_note
          ? textElement('p', 'diag-supply-note', supply.manufacturer_note)
          : null;

        var details = document.createElement('details');
        details.className = 'diag-supply-details';
        details.appendChild(textElement('summary', '', 'Valores SNMP recibidos'));
        var detailList = document.createElement('dl');
        var fields = [
          ['Índice de tabla', supply.index],
          ['Nivel (prtMarkerSuppliesLevel)', supply.level_raw],
          ['Capacidad máxima (prtMarkerSuppliesMaxCapacity)', supply.max_capacity_raw],
          ['Unidad (prtMarkerSuppliesSupplyUnit)', supply.unit_label + (supply.unit === null || supply.unit === undefined ? '' : ' · código ' + supply.unit)],
          ['Capacidad interpretada', supply.max_capacity_status],
          ['Porcentaje mostrado', supply.percentage === null || supply.percentage === undefined ? null : String(supply.percentage) + '%'],
          ['Origen del porcentaje', supply.percentage_method_label],
          ['Clase', supply.class_label],
          ['OID de nivel', supply.oids && supply.oids.level],
          ['OID de capacidad', supply.oids && supply.oids.max_capacity],
          ['OID de unidad', supply.oids && supply.oids.unit],
          ['Colorante (prtMarkerColorantValue)', supply.colorant],
          ['Índice de colorante (prtMarkerSuppliesColorantIndex)', supply.colorant_index],
          ['Tipo SNMP', supply.type]
        ];
        if (supply.raw_values && typeof supply.raw_values === 'object') {
          Object.keys(supply.raw_values).forEach(function (key) {
            var raw = supply.raw_values[key];
            if (!raw || typeof raw !== 'object') return;
            fields.push(['Valor original ' + key + ' · ' + raw.oid, raw.value]);
          });
        }
        fields.forEach(function (field) {
          if (field[1] === null || field[1] === undefined || field[1] === '') return;
          detailList.appendChild(textElement('dt', '', field[0]));
          detailList.appendChild(textElement('dd', '', field[1]));
        });
        details.appendChild(detailList);
        suppliesList.appendChild(row);
        if (manufacturerNote) suppliesList.appendChild(manufacturerNote);
        suppliesList.appendChild(details);
      });
      suppliesPanel.appendChild(suppliesList);
      target.appendChild(suppliesPanel);
    }
  }

  function initSnmpProfileEditor() {
    var versionSelect = document.querySelector('[data-profile-version]');
    var securitySelect = document.querySelector('[data-security-level]');
    if (!versionSelect) return;

    function updateProfileFields() {
      var isV3 = versionSelect.value === '3';
      var community = document.querySelector('[data-profile-community]');
      var v3 = document.querySelector('[data-profile-v3]');
      if (community) community.hidden = isV3;
      if (v3) v3.hidden = !isV3;
      updateSecurityFields();
    }

    function updateSecurityFields() {
      if (!securitySelect) return;
      var level = securitySelect.value;
      var auth = document.querySelector('[data-v3-auth]');
      var privacy = document.querySelector('[data-v3-privacy]');
      if (auth) auth.hidden = level === 'noAuthNoPriv';
      if (privacy) privacy.hidden = level !== 'authPriv';
    }

    versionSelect.addEventListener('change', updateProfileFields);
    if (securitySelect) securitySelect.addEventListener('change', updateSecurityFields);
    updateProfileFields();
  }

  function initDiagnostics() {
    var modal = document.getElementById('diagnostics-modal');
    if (!modal) return;

    var csrfElement = document.getElementById('diagnostic-csrf');
    var printerSelect = document.getElementById('diagnostic-printer-id');
    var snmpResult = document.getElementById('snmp-diagnostic-result');
    var glpiResult = document.getElementById('glpi-diagnostic-result');
    var snmpButton = document.getElementById('run-snmp-diagnostic');
    var glpiButton = document.getElementById('run-glpi-diagnostic');
    var glpiSyncButton = document.getElementById('run-glpi-sync');
    var snmpProfileNote = document.getElementById('diagnostic-snmp-profile-note');

    function switchTab(name) {
      modal.querySelectorAll('[data-diagnostic-tab]').forEach(function (tab) {
        var active = tab.getAttribute('data-diagnostic-tab') === name;
        tab.classList.toggle('active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      modal.querySelectorAll('[data-diagnostic-pane]').forEach(function (pane) {
        pane.hidden = pane.getAttribute('data-diagnostic-pane') !== name;
      });
    }

    function clearDiagnostic(target, message) {
      if (!target) return;
      target.replaceChildren(textElement('div', 'empty-diagnostic', message));
    }

    function openModal(name, printerId, profileId, profileName) {
      switchTab(name === 'glpi' ? 'glpi' : 'snmp');
      var previousProfileId = modal.dataset.snmpProfileId || '';
      var nextProfileId = profileId ? String(profileId) : '';
      if (previousProfileId !== nextProfileId) {
        clearDiagnostic(snmpResult, 'Cambió el perfil de prueba. Ejecuta una nueva consulta SNMP.');
      }
      if (profileId) {
        modal.dataset.snmpProfileId = String(profileId);
        if (snmpProfileNote) snmpProfileNote.textContent = 'Se probará el perfil “' + (profileName || ('#' + profileId)) + '” sin cambiar la asignación guardada de la impresora.';
      } else {
        delete modal.dataset.snmpProfileId;
        if (snmpProfileNote) snmpProfileNote.textContent = 'Se utiliza el perfil asignado a la impresora seleccionada. Al cambiar de impresora se limpia el resultado anterior.';
      }
      if (printerId && printerSelect) {
        var requestedPrinterId = String(printerId);
        if (printerSelect.value !== requestedPrinterId) {
          printerSelect.value = requestedPrinterId;
          clearDiagnostic(snmpResult, 'Se cambió la impresora. Ejecuta una nueva prueba SNMP para consultar sus datos.');
        }
      }
      if (typeof modal.showModal === 'function') {
        if (!modal.open) modal.showModal();
      } else {
        modal.setAttribute('open', 'open');
      }
    }

    function runDiagnostic(action, target, button, extra) {
      if (!csrfElement || !csrfElement.value) {
        appendDiagnostic(target, {success: false, title: 'Sesión no disponible', summary: 'Recarga la página e inicia sesión nuevamente.'});
        return;
      }
      var originalText = button.textContent;
      var requestedPrinterId = extra && extra.printer_id ? String(extra.printer_id) : null;
      button.disabled = true;
      setButtonLabel(button, action === 'sync_glpi' ? 'Sincronizando…' : 'Probando…');
      target.replaceChildren(textElement('div', 'empty-diagnostic', action === 'sync_glpi' ? 'Consultando SNMP, verificando la serie exacta y sincronizando contador y consumibles compatibles con GLPI…' : 'Ejecutando diagnóstico. Esta operación puede tardar varios segundos…'));

      var body = new URLSearchParams();
      body.set('action', action);
      body.set('_csrf', csrfElement.value);
      Object.keys(extra || {}).forEach(function (key) { body.set(key, String(extra[key])); });

      fetch('index.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        body: body.toString()
      }).then(function (response) {
        return response.json().then(function (json) {
          if (!response.ok && !json.title) {
            throw new Error('El servidor respondió HTTP ' + response.status + '.');
          }
          return json;
        });
      }).then(function (json) {
        if (requestedPrinterId && printerSelect && printerSelect.value !== requestedPrinterId) return;
        appendDiagnostic(target, json);
      }).catch(function (error) {
        if (requestedPrinterId && printerSelect && printerSelect.value !== requestedPrinterId) return;
        appendDiagnostic(target, {success: false, title: 'Error de comunicación', summary: error.message || 'No fue posible completar el diagnóstico.'});
      }).finally(function () {
        button.disabled = false;
        setButtonLabel(button, originalText);
      });
    }

    document.querySelectorAll('[data-open-diagnostics]').forEach(function (button) {
      if (button.disabled) return;
      button.addEventListener('click', function () {
        if (button.disabled) return;
        openModal(button.getAttribute('data-open-diagnostics') || 'snmp', button.getAttribute('data-printer-id'), button.getAttribute('data-profile-id'), button.getAttribute('data-profile-name'));
      });
    });
    modal.querySelectorAll('[data-close-diagnostics]').forEach(function (button) {
      button.addEventListener('click', function () {
        if (typeof modal.close === 'function') modal.close();
        else modal.removeAttribute('open');
      });
    });
    modal.querySelectorAll('[data-diagnostic-tab]').forEach(function (tab) {
      tab.addEventListener('click', function () { switchTab(tab.getAttribute('data-diagnostic-tab')); });
    });
    if (printerSelect) {
      printerSelect.addEventListener('change', function () {
        clearDiagnostic(snmpResult, 'Impresora cambiada. Ejecuta una nueva prueba SNMP para consultar sus datos.');
      });
    }

    if (snmpButton) {
      snmpButton.addEventListener('click', function () {
        if (!printerSelect || !printerSelect.value) {
          appendDiagnostic(snmpResult, {success: false, title: 'No hay impresoras activas', summary: 'Registra o habilita una impresora antes de probar SNMP.'});
          return;
        }
        var diagnosticParams = {printer_id: printerSelect.value};
        if (modal.dataset.snmpProfileId) diagnosticParams.profile_id = modal.dataset.snmpProfileId;
        runDiagnostic('diagnose_snmp', snmpResult, snmpButton, diagnosticParams);
      });
    }
    if (glpiButton) {
      glpiButton.addEventListener('click', function () {
        runDiagnostic('diagnose_glpi', glpiResult, glpiButton, {});
      });
    }
    if (glpiSyncButton) {
      glpiSyncButton.addEventListener('click', function () {
        if (!printerSelect || !printerSelect.value) {
          appendDiagnostic(snmpResult, {success: false, title: 'No hay impresoras activas', summary: 'Registra o habilita una impresora antes de sincronizar.'});
          return;
        }
        runDiagnostic('sync_glpi', snmpResult, glpiSyncButton, {printer_id: printerSelect.value});
      });
    }
    var bulkSyncButton = document.getElementById('sync-all-glpi');
    var bulkSyncStatus = document.getElementById('sync-all-glpi-status');
    var bulkConfirmModal = document.getElementById('bulk-sync-confirm-modal');
    var bulkConfirmButton = document.getElementById('confirm-bulk-sync');
    var bulkConfirmCount = document.getElementById('bulk-sync-confirm-count');
    var bulkConfirmMode = document.getElementById('bulk-sync-confirm-mode');
    var bulkSyncRunning = false;
    var pendingBulkTargets = [];

    function closeBulkConfirm() {
      if (!bulkConfirmModal) return;
      if (typeof bulkConfirmModal.close === 'function' && bulkConfirmModal.open) bulkConfirmModal.close();
      else bulkConfirmModal.removeAttribute('open');
    }

    function openBulkConfirm() {
      if (!bulkConfirmModal) return false;
      if (typeof bulkConfirmModal.showModal === 'function') {
        if (!bulkConfirmModal.open) bulkConfirmModal.showModal();
      } else {
        bulkConfirmModal.setAttribute('open', 'open');
      }
      return true;
    }

    function copyBulkData(payload, button, status) {
      setButtonLabel(button, 'Copiando…');
      var copyTask = copyDiagnosticPayload(payload, button);
      button.disabled = true;
      copyTask.then(function (result) {
        if (result.copied) {
          setButtonLabel(button, 'Reporte copiado');
          status.textContent = 'Se copiaron los resultados completos de todas las impresoras.';
        } else {
          setButtonLabel(button, 'Seleccionar reporte');
          status.textContent = 'El navegador bloqueó el portapapeles; se mostrará el texto completo para copiar manualmente.';
          showManualCopyFallback(bulkSyncStatus, result.content, button, status);
        }
      }).catch(function () {
        var content = 'SMNP Printer — Reporte de sincronización global\n' + JSON.stringify(payload, null, 2);
        setButtonLabel(button, 'Seleccionar reporte');
        status.textContent = 'No fue posible copiar automáticamente. Se muestra el reporte para copiar manualmente.';
        showManualCopyFallback(bulkSyncStatus, content, button, status);
      }).finally(function () { button.disabled = false; });
    }

    function appendBulkResult(resultsList, target, json) {
      var success = Boolean(json && json.success);
      var name = String(target.name || ('Impresora #' + Number(target.id || 0)));
      var ip = String(target.ip_address || target.ip || 'IP no disponible');
      var entry = document.createElement('li');
      entry.className = success ? 'success' : 'failure';
      var details = document.createElement('details');
      details.className = 'bulk-sync-entry';
      details.open = !success;
      var summary = document.createElement('summary');
      summary.appendChild(textElement('strong', '', name + ' · ' + ip));
      summary.appendChild(textElement('span', success ? 'bulk-result-status success' : 'bulk-result-status failure', success ? 'Correcto' : 'Error'));
      details.appendChild(summary);

      var content = document.createElement('div');
      content.className = 'bulk-sync-entry-content';
      content.appendChild(textElement('h4', '', String((json && json.title) || (success ? 'Sincronización completada' : 'No se completó la sincronización'))));
      content.appendChild(textElement('p', 'bulk-sync-summary', String((json && json.summary) || 'El servidor no proporcionó un resumen.')));

      var checks = Array.isArray(json && json.checks) ? json.checks : [];
      if (checks.length) {
        var checksSection = document.createElement('section');
        checksSection.className = 'bulk-sync-checks';
        checksSection.appendChild(textElement('h5', '', 'Detalle de comprobaciones'));
        var checkList = document.createElement('ul');
        checks.forEach(function (check) {
          var item = document.createElement('li');
          item.className = 'warning' === check.status ? 'warning' : (check.status === 'error' ? 'failure' : '');
          item.appendChild(textElement('strong', '', String(check.label || 'Comprobación')));
          item.appendChild(textElement('p', '', String(check.message || 'Sin detalle.')));
          checkList.appendChild(item);
        });
        checksSection.appendChild(checkList);
        content.appendChild(checksSection);
      }

      var catalog = Array.isArray(json && json.catalog) ? json.catalog : [];
      if (catalog.length) {
        var catalogSection = document.createElement('section');
        catalogSection.className = 'bulk-sync-catalog';
        catalogSection.appendChild(textElement('h5', '', 'Catálogo de cartuchos y compatibilidades'));
        var catalogList = document.createElement('ul');
        catalog.forEach(function (item) {
          var row = document.createElement('li');
          var label = String(item.name || item.reference || 'Modelo de tóner')
            + ' · ' + String(item.status || 'revisado')
            + (item.catalog_reference ? ' · SKU ' + String(item.catalog_reference) : '')
            + (item.cartridge_item_id ? ' · CartridgeItem #' + String(item.cartridge_item_id) : '');
          row.appendChild(textElement('strong', '', label));
          if (item.reason) row.appendChild(textElement('p', 'bulk-sync-reason', String(item.reason)));
          catalogList.appendChild(row);
        });
        catalogSection.appendChild(catalogList);
        content.appendChild(catalogSection);
      }

      if (json && json.counter) {
        var counterSection = document.createElement('section');
        counterSection.className = 'bulk-sync-extra';
        counterSection.appendChild(textElement('h5', '', 'Contador acumulado'));
        var counterText = String(json.counter.status || 'Sin estado');
        if (json.counter.sent_value !== undefined) counterText += ' · Enviado: ' + String(json.counter.sent_value);
        else if (json.counter.value !== undefined && json.counter.value !== null) counterText += ' · SNMP: ' + String(json.counter.value);
        if (json.counter.glpi_current !== undefined) counterText += ' · GLPI: ' + String(json.counter.glpi_current);
        if (json.counter.reason) counterText += ' · ' + String(json.counter.reason);
        counterSection.appendChild(textElement('p', '', counterText));
        content.appendChild(counterSection);
      }

      var consumables = Array.isArray(json && json.consumables) ? json.consumables : [];
      if (consumables.length) {
        var consumablesSection = document.createElement('section');
        consumablesSection.className = 'bulk-sync-extra';
        consumablesSection.appendChild(textElement('h5', '', 'Niveles de consumibles'));
        var consumablesList = document.createElement('ul');
        consumables.forEach(function (consumable) {
          var item = document.createElement('li');
          var label = String(consumable.label || consumable.name || consumable.description || consumable.property || 'Consumible')
            + ' · ' + String(consumable.status || 'revisado');
          if (consumable.percentage !== undefined) label += ' · SNMP ' + String(consumable.percentage) + '%';
          if (consumable.sent_value !== undefined) label += ' · GLPI ' + String(consumable.sent_value) + '%';
          if (consumable.kept_glpi_row_id) label += ' · GLPI #' + String(consumable.kept_glpi_row_id);
          item.appendChild(textElement('strong', '', label));
          if (consumable.reason) item.appendChild(textElement('p', 'bulk-sync-reason', String(consumable.reason)));
          consumablesList.appendChild(item);
        });
        consumablesSection.appendChild(consumablesList);
        content.appendChild(consumablesSection);
      }

      if (json && json.printer_log) {
        var logSection = document.createElement('section');
        logSection.className = 'bulk-sync-extra';
        logSection.appendChild(textElement('h5', '', 'Histórico diario PrinterLog'));
        logSection.appendChild(textElement('p', '', String(json.printer_log.message || json.printer_log.reason || json.printer_log.status || 'Sin detalle.')));
        content.appendChild(logSection);
      }

      var rawDetails = document.createElement('details');
      rawDetails.className = 'bulk-sync-raw';
      rawDetails.appendChild(textElement('summary', '', 'Ver datos completos de esta impresora (JSON)'));
      var rawPre = document.createElement('pre');
      rawPre.textContent = JSON.stringify(json || {}, null, 2);
      rawDetails.appendChild(rawPre);
      content.appendChild(rawDetails);

      var copyRow = document.createElement('div');
      copyRow.className = 'bulk-sync-copy-row';
      var copyOne = textElement('button', 'button small secondary', 'Copiar detalle');
      setButtonIcon(copyOne, 'Copiar detalle');
      copyOne.type = 'button';
      var copyOneStatus = textElement('span', 'diag-copy-status', '');
      copyOne.addEventListener('click', function () {
        copyBulkData({printer: target, result: json || {}}, copyOne, copyOneStatus);
      });
      copyRow.appendChild(copyOne);
      copyRow.appendChild(copyOneStatus);
      content.appendChild(copyRow);

      details.appendChild(content);
      entry.appendChild(details);
      resultsList.appendChild(entry);
    }

    document.querySelectorAll('[data-sync-glpi-printer-id]').forEach(function (button) {
      button.addEventListener('click', function () {
        if (bulkSyncRunning) return;
        openModal('snmp', button.getAttribute('data-sync-glpi-printer-id'), null, null);
        if (glpiSyncButton) glpiSyncButton.click();
      });
    });

    if (bulkConfirmModal) {
      bulkConfirmModal.querySelectorAll('[data-close-bulk-confirm]').forEach(function (button) {
        button.addEventListener('click', closeBulkConfirm);
      });
      bulkConfirmModal.addEventListener('click', function (event) {
        if (event.target === bulkConfirmModal) closeBulkConfirm();
      });
    }

    if (bulkSyncButton && bulkSyncStatus && bulkConfirmModal && bulkConfirmButton) {
      bulkSyncButton.addEventListener('click', function () {
        if (bulkSyncRunning || !csrfElement || !csrfElement.value) return;

        try {
          pendingBulkTargets = JSON.parse(bulkSyncButton.getAttribute('data-printer-targets') || '[]');
        } catch (error) {
          bulkSyncStatus.hidden = false;
          bulkSyncStatus.textContent = 'No se pudo leer la lista de impresoras activas. Recarga la página.';
          return;
        }
        if (!Array.isArray(pendingBulkTargets) || pendingBulkTargets.length === 0) {
          bulkSyncStatus.hidden = false;
          bulkSyncStatus.textContent = 'No hay impresoras activas para sincronizar.';
          return;
        }
        if (bulkConfirmCount) bulkConfirmCount.textContent = pendingBulkTargets.length + ' impresoras activas';
        if (bulkConfirmMode) bulkConfirmMode.textContent = 'REST API V1 · User Token';
        openBulkConfirm();
      });

      bulkConfirmButton.addEventListener('click', function () {
        if (bulkSyncRunning || pendingBulkTargets.length === 0) return;
        closeBulkConfirm();
        bulkSyncRunning = true;
        var targets = pendingBulkTargets.slice();
        pendingBulkTargets = [];
        var originalLabel = bulkSyncButton.textContent;
        var previousRowStates = [];
        document.querySelectorAll('[data-sync-glpi-printer-id]').forEach(function (rowButton) {
          previousRowStates.push({button: rowButton, disabled: rowButton.disabled});
          rowButton.disabled = true;
        });
        bulkSyncButton.disabled = true;
        bulkSyncStatus.hidden = false;
        bulkSyncStatus.className = 'bulk-sync-status';
        bulkSyncStatus.replaceChildren();

        var progress = textElement('strong', '', 'Preparando sincronización de ' + targets.length + ' impresoras…');
        var summaryLine = textElement('p', 'bulk-sync-final-summary', '');
        var copyAll = textElement('button', 'button small secondary', 'Copiar reporte completo');
        setButtonIcon(copyAll, 'Copiar reporte completo');
        copyAll.type = 'button';
        copyAll.disabled = true;
        var copyAllStatus = textElement('span', 'diag-copy-status', '');
        var resultsList = document.createElement('ul');
        resultsList.className = 'bulk-sync-results';
        bulkSyncStatus.appendChild(progress);
        bulkSyncStatus.appendChild(summaryLine);
        var copyRow = document.createElement('div');
        copyRow.className = 'bulk-sync-copy-row';
        copyRow.appendChild(copyAll);
        copyRow.appendChild(copyAllStatus);
        bulkSyncStatus.appendChild(copyRow);
        bulkSyncStatus.appendChild(resultsList);
        var succeeded = 0;
        var failed = 0;
        var bulkResults = [];

        var actualTotal = targets.length;
        var completed = false;

        function finishBulkSync(serverSummary) {
          if (completed) return;
          completed = true;
          copyAll.disabled = bulkResults.length === 0;
          progress.textContent = 'Sincronización global finalizada: ' + succeeded + ' correctas, ' + failed + ' con error, de ' + actualTotal + ' impresoras activas.';
          summaryLine.textContent = serverSummary || (failed === 0
            ? 'Todas las impresoras activas terminaron correctamente.'
            : 'Abre cada impresora con error para consultar las comprobaciones y el motivo completo. Las demás impresoras sí se procesaron.');
          copyAll.addEventListener('click', function () {
            copyBulkData({title: 'Reporte completo de sincronización global', success: failed === 0, succeeded: succeeded, failed: failed, total: actualTotal, api_mode: 'legacy_v1', printers: bulkResults}, copyAll, copyAllStatus);
          });
          bulkSyncButton.disabled = false;
          setButtonLabel(bulkSyncButton, originalLabel);
          previousRowStates.forEach(function (entry) { entry.button.disabled = entry.disabled; });
          bulkSyncRunning = false;
        }

        var renderedIndexes = Object.create(null);
        var pollOffset = 0;
        var serverRequestSettled = false;
        var serverRequestError = '';
        var serverRequestMayStillRun = false;
        var missingRunPolls = 0;
        var pollTimer = null;
        var runToken;

        function renderPrinterResult(index, record) {
          if (renderedIndexes[index]) return;
          renderedIndexes[index] = true;
          var target = record && record.printer ? record.printer : {};
          var result = record && record.result ? record.result : {};
          bulkResults[index - 1] = {printer: target, result: result};
          appendBulkResult(resultsList, target, result);
        }

        function applyProgress(payload) {
          if (!payload || !payload.found) return false;
          missingRunPolls = 0;
          actualTotal = Number(payload.total || actualTotal);
          var records = Array.isArray(payload.printers) ? payload.printers : [];
          var from = Number(payload.from || 0);
          records.forEach(function (record, offset) {
            renderPrinterResult(from + offset + 1, record);
          });
          pollOffset = Math.max(pollOffset, Number(payload.processed || (from + records.length)));
          succeeded = Number(payload.succeeded || 0);
          failed = Number(payload.failed || 0);
          progress.textContent = 'Procesadas ' + pollOffset + ' de ' + actualTotal + ' impresoras. API REST V1.';
          summaryLine.textContent = 'Correctas: ' + succeeded + ' · Con error: ' + failed + '. Cada resultado aparece al confirmarse en el historial local; el servidor continúa con la siguiente impresora.';
          setButtonLabel(bulkSyncButton, pollOffset + '/' + actualTotal + ' sincronizadas…');
          copyAll.disabled = bulkResults.filter(Boolean).length === 0;
          return true;
        }

        function finishFromServer(payload) {
          var records = Array.isArray(payload && payload.printers) ? payload.printers : [];
          records.forEach(function (record, index) { renderPrinterResult(index + 1, record); });
          if (payload && typeof payload.total !== 'undefined') actualTotal = Number(payload.total);
          if (payload && typeof payload.succeeded !== 'undefined') succeeded = Number(payload.succeeded);
          if (payload && typeof payload.failed !== 'undefined') failed = Number(payload.failed);
          if (pollTimer !== null) window.clearTimeout(pollTimer);
          finishBulkSync(String((payload && payload.summary) || (serverRequestError || 'La sincronización global terminó.')));
        }

        function pollBulkProgress() {
          if (completed) return;
          var pollBody = new URLSearchParams();
          pollBody.set('action', 'poll_glpi_bulk');
          pollBody.set('_csrf', csrfElement.value);
          pollBody.set('poll_token', runToken);
          pollBody.set('after', String(pollOffset));
          fetch('index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest'},
            body: pollBody.toString()
          }).then(function (response) {
            return response.json().then(function (payload) {
              if (!response.ok) throw new Error(String(payload.message || ('HTTP ' + response.status)));
              return payload;
            });
          }).then(function (payload) {
            var found = applyProgress(payload);
            if (payload && payload.complete && serverRequestSettled) {
              finishFromServer({
                printers: [], total: payload.total, succeeded: payload.succeeded,
                failed: payload.failed, api_mode: 'legacy_v1', summary: payload.summary
              });
              return;
            }
            if (!found && serverRequestSettled && serverRequestError) {
              missingRunPolls++;
              if (!serverRequestMayStillRun || missingRunPolls >= 430) {
                finishBulkSync(serverRequestError);
                return;
              }
              summaryLine.textContent = serverRequestError + ' El servidor puede seguir esperando el bloqueo compartido; se continúa buscando el registro de esta ejecución.';
              pollTimer = window.setTimeout(pollBulkProgress, 1400);
              return;
            }
            pollTimer = window.setTimeout(pollBulkProgress, 650);
          }).catch(function (error) {
            // A transient SQLite/read or IIS request failure must not cancel the
            // synchronization request. Retry the short progress query.
            summaryLine.textContent = 'La sincronización continúa. Reintentando consultar el progreso: ' + String(error && error.message ? error.message : error);
            if (serverRequestSettled && serverRequestError && pollOffset === 0 && !serverRequestMayStillRun) {
              finishBulkSync(serverRequestError);
              return;
            }
            pollTimer = window.setTimeout(pollBulkProgress, 1400);
          });
        }

        function createPollToken() {
          if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') {
            throw new Error('Este navegador no permite generar un identificador seguro para mostrar el progreso incremental. Utiliza HTTPS y un navegador actualizado.');
          }
          var bytes = new Uint8Array(32);
          window.crypto.getRandomValues(bytes);
          return Array.prototype.map.call(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
        }

        try {
          runToken = createPollToken();
        } catch (error) {
          finishBulkSync(String(error && error.message ? error.message : error));
          return;
        }

        var body = new URLSearchParams();
        body.set('action', 'sync_glpi_bulk');
        body.set('_csrf', csrfElement.value);
                body.set('poll_token', runToken);

        // Start the single server-side sequential batch. A separate short poll
        // reads committed per-printer results so IIS/FastCGI buffering cannot
        // hide progress until the long request finishes.
        fetch('index.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest'},
          body: body.toString()
        }).then(function (response) {
          return response.json().then(function (payload) {
            if (!response.ok || (payload && payload.type === 'error')) {
              var serverError = new Error(String(payload.message || ('El servidor respondió HTTP ' + response.status + '.')));
              serverError.responseReceived = true;
              throw serverError;
            }
            return payload;
          });
        }).then(function (payload) {
          serverRequestSettled = true;
          if (pollTimer !== null) window.clearTimeout(pollTimer);
          finishFromServer(payload);
        }).catch(function (error) {
          serverRequestSettled = true;
          serverRequestError = String(error && error.message ? error.message : 'No fue posible completar la solicitud.');
          serverRequestMayStillRun = !(error && error.responseReceived);
          // Keep polling in case the long request reached PHP and is still
          // finishing after a client/network-side interruption or lock wait.
          summaryLine.textContent = serverRequestError + ' Se comprobará el historial para recuperar los resultados ya guardados.';
          pollBulkProgress();
        });

        pollBulkProgress();

      });
    }

    modal.addEventListener('click', function (event) {
      if (event.target === modal) {
        if (typeof modal.close === 'function') modal.close();
        else modal.removeAttribute('open');
      }
    });
    modal.addEventListener('cancel', function (event) {
      event.preventDefault();
      if (typeof modal.close === 'function') modal.close();
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    applyTheme(currentPreference);
    document.querySelectorAll('[data-theme-picker]').forEach(function (selector) {
      selector.addEventListener('change', function () { savePreference(selector.value); });
    });

    if (mediaQuery) {
      var onSystemThemeChange = function () {
        if (readPreference() === 'system') applyTheme('system');
      };
      if (typeof mediaQuery.addEventListener === 'function') mediaQuery.addEventListener('change', onSystemThemeChange);
      else if (typeof mediaQuery.addListener === 'function') mediaQuery.addListener(onSystemThemeChange);
    }

    document.querySelectorAll('[data-printer-ticket-toggle]').forEach(function (form) {
      var checkbox = form.querySelector('input[type="checkbox"][name="enabled"]');
      if (!checkbox) return;
      checkbox.addEventListener('change', function () {
        var label = checkbox.closest('label');
        var text = label ? label.querySelector('span') : null;
        if (text) text.textContent = checkbox.checked ? 'Activado' : 'Desactivado';
        form.submit();
      });
    });

    initSnmpProfileEditor();
    initDiagnostics();
  });
}());
