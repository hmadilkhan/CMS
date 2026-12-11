/*
 * Solar Quote - the public "how much solar fits on my roof" tool.
 * docs/solar-quote.md. The page (resources/views/solar-quote/app.blade.php)
 * is a shell; this file drives the steps. Every price, panel count and saving
 * shown comes from POST estimate - nothing is priced in the browser.
 */
(function () {
    'use strict';

    var cfg = window.SolarQuote || {};
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;
    var STEPS = ['address', 'roof', 'home', 'solar', 'battery', 'review', 'done'];
    var STORE = 'solarQuote.v1';

    var $ = function (sel, root) { return (root || document).querySelector(sel); };
    var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

    var state = load() || fresh();

    // Google Maps objects (not stored).
    var map = null, marker = null, mapsReady = false;
    var panelShapes = [], drawn = [], drawingPath = [], drawingShape = null, firstPointMarker = null;
    var estimateSeq = 0;
    var billReading = false;

    function fresh() {
        return {
            step: 'address', reached: 0, place: null,
            roof: { mode: 'solar_api', insights: null, polygons: [], why: '' },
            home: { first_name: '', last_name: '', email: '', phone: '', utility_company_id: '', monthly_bill: 200, day_share: 45, bill: null },
            coverage: null, battery: 'none', inverter_type_id: null, module_type_id: null,
            estimate: null, token: null, reference: null, tab: 'summary', message: ''
        };
    }

    function load() {
        try { return JSON.parse(sessionStorage.getItem(STORE)); } catch (e) { return null; }
    }

    function save() {
        try { sessionStorage.setItem(STORE, JSON.stringify(state)); } catch (e) { /* private mode */ }
    }

    // ---------- formatting ----------
    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function num(value, digits) {
        return Number(value || 0).toLocaleString('en-US', { maximumFractionDigits: digits || 0, minimumFractionDigits: digits && digits > 0 && value % 1 ? 1 : 0 });
    }
    function money(value) { return '$' + num(Math.round(value || 0)); }
    function shortMoney(value) {
        value = Number(value || 0);
        if (value >= 1000) { return '$' + (value / 1000).toLocaleString('en-US', { maximumFractionDigits: 1 }) + 'k'; }
        return money(value);
    }

    // ---------- server ----------
    function api(url, body, method) {
        var options = {
            method: method || 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        };
        if (body && options.method !== 'GET') {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(body);
        }
        return fetch(url, options).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (response.status === 419) { data = { message: 'This page has expired. Please reload it.' }; }
                if (response.status === 429) { data = { message: 'Too many requests - please wait a minute and try again.' }; }
                data._status = response.status;
                data._ok = response.ok;
                return data;
            });
        }).catch(function () {
            return { _ok: false, _status: 0, message: 'Could not reach the server. Check your connection and try again.' };
        });
    }

    function firstError(data) {
        if (data && data.errors) {
            var keys = Object.keys(data.errors);
            if (keys.length) { return data.errors[keys[0]][0]; }
        }
        return (data && data.message) || 'Something went wrong. Please try again.';
    }

    function busy(on) { $('#sq-busy').hidden = !on; }

    function choices(extra) {
        var body = {
            lat: state.place && state.place.lat,
            lng: state.place && state.place.lng,
            roof_mode: state.roof.mode,
            monthly_bill: Number(state.home.monthly_bill),
            utility_company_id: state.home.utility_company_id ? Number(state.home.utility_company_id) : null,
            day_share: Number(state.home.day_share),
            coverage: state.coverage,
            battery: state.battery,
            inverter_type_id: state.inverter_type_id,
            module_type_id: state.module_type_id,
            bill_token: billToken()
        };
        if (state.roof.mode === 'manual') { body.polygons = state.roof.polygons; }
        return Object.assign(body, extra || {});
    }

    function fetchEstimate() {
        var seq = ++estimateSeq;
        document.body.classList.add('sq-updating');
        return api(cfg.routes.estimate, choices()).then(function (data) {
            if (seq !== estimateSeq) { return data; }
            document.body.classList.remove('sq-updating');
            if (!data._ok) {
                if (data.roof_missing) {
                    state.roof.mode = 'manual';
                    state.roof.why = data.message;
                    goto('roof');
                } else {
                    alert(firstError(data));
                }
                return data;
            }
            state.estimate = data;
            state.coverage = data.selected_coverage;
            state.battery = data.selected_battery;
            state.inverter_type_id = data.equipment.inverter.id;
            state.module_type_id = data.equipment.module.id;
            save();
            render();
            return data;
        });
    }

    // ---------- navigation ----------
    function goto(step) {
        var index = STEPS.indexOf(step);
        if (index < 0) { return; }
        if (step !== 'address' && !state.place) { step = 'address'; index = 0; }
        if (['solar', 'battery', 'review'].indexOf(step) >= 0 && !state.token) { step = 'home'; index = 2; }

        state.step = step;
        state.reached = Math.max(state.reached || 0, index);
        save();
        render();
        window.scrollTo({ top: 0, behavior: 'smooth' });

        if (step === 'roof') { enterRoof(); }
        if (['solar', 'battery', 'review'].indexOf(step) >= 0 && !state.estimate) { fetchEstimate(); }
    }

    function restart() {
        if (state.step !== 'done' && !confirm('Start over? Your answers will be cleared.')) { return; }
        clearDrawing();
        clearPanels();
        state = fresh();
        save();
        if (marker) { marker.setMap(null); marker = null; }
        $('#sq-address').value = '';
        $('#sq-confirm').hidden = true;
        render();
    }

    // ---------- rendering ----------
    function render() {
        $$('.sq-step').forEach(function (section) { section.hidden = section.dataset.step !== state.step; });

        var current = STEPS.indexOf(state.step);
        $$('[data-step-dot]').forEach(function (dot) {
            var index = STEPS.indexOf(dot.dataset.stepDot);
            dot.classList.toggle('is-current', index === current);
            dot.classList.toggle('is-done', index < current || (state.step === 'done'));
            dot.classList.toggle('is-reachable', index <= (state.reached || 0) && state.step !== 'done');
        });
        $$('[data-action="restart"]').forEach(function (button) { if (button.closest('.sq-header')) { button.hidden = state.step === 'address'; } });

        placeMap();

        if (state.step === 'address') { renderAddress(); }
        if (state.step === 'roof') { renderRoof(); }
        if (state.step === 'home') { renderHome(); }
        if (state.step === 'solar') { renderSolar(); }
        if (state.step === 'battery') { renderBattery(); }
        if (state.step === 'review') { renderReview(); }
        if (state.step === 'done') { $('#sq-done-ref').textContent = state.reference || ''; }

        syncMapOverlays();
    }

    function placeMap() {
        var wrap = $('#sq-map-wrap');
        var section = $('.sq-step[data-step="' + state.step + '"]');
        var slot = section && section.querySelector('.sq-map-slot');
        if (state.step === 'review' && state.tab !== 'roofmap') { slot = null; }
        var target = slot || $('#sq-map-home');
        if (wrap.parentNode !== target) { target.appendChild(wrap); }
    }

    function renderAddress() {
        if (state.place) {
            $('#sq-confirm').hidden = false;
            $('#sq-confirm-address').textContent = state.place.address;
            if (!$('#sq-address').value) { $('#sq-address').value = state.place.address; }
        }
        if (!cfg.mapsKey) {
            showAddressError('The map is not configured yet (missing Google Maps key).');
        }
    }

    function showAddressError(message) {
        var el = $('#sq-address-error');
        el.textContent = message || '';
        el.hidden = !message;
    }

    // ---------- step 1: address ----------
    function setPlace(place) {
        state.place = place;
        state.roof = { mode: 'solar_api', insights: null, polygons: [], why: '' };
        state.estimate = null;
        state.coverage = null;
        clearDrawing();
        clearPanels();
        save();
        showAddressError('');
        if (map) {
            map.setCenter({ lat: place.lat, lng: place.lng });
            map.setZoom(20);
            placeMarker();
        }
        render();
    }

    function placeMarker() {
        if (!map || !state.place) { return; }
        if (!marker) {
            marker = new google.maps.Marker({ map: map, draggable: true, position: { lat: state.place.lat, lng: state.place.lng }, title: 'Your home' });
            marker.addListener('dragend', function () {
                var position = marker.getPosition();
                state.place.lat = position.lat();
                state.place.lng = position.lng();
                state.roof.insights = null;
                state.estimate = null;
                clearPanels();
                save();
            });
        } else {
            marker.setPosition({ lat: state.place.lat, lng: state.place.lng });
        }
    }

    // Places API (New) components: { longText, shortText, types }.
    function addressParts(components) {
        var parts = { city: null, state: null, zip: null };
        (components || []).forEach(function (c) {
            var types = c.types || [];
            if (types.indexOf('locality') >= 0) { parts.city = c.longText; }
            else if (!parts.city && types.indexOf('sublocality') >= 0) { parts.city = c.longText; }
            else if (types.indexOf('administrative_area_level_1') >= 0) { parts.state = c.shortText; }
            else if (types.indexOf('postal_code') >= 0) { parts.zip = c.longText; }
        });
        return parts;
    }

    // Address suggestions from the Places API (New), drawn under our own input.
    // The legacy google.maps.places.Autocomplete widget is closed to projects
    // made after March 2025. Without Places, typing + "Find my roof" still
    // geocodes on the server.
    var suggest = { items: [], active: -1, token: null, timer: null, seq: 0, off: false };

    function bindAddressSuggestions() {
        var places = google.maps.places;
        if (!places || !places.AutocompleteSuggestion || !places.AutocompleteSessionToken) { return; }
        var input = $('#sq-address');

        input.addEventListener('input', function () {
            clearTimeout(suggest.timer);
            suggest.timer = setTimeout(fetchSuggestions, 200);
        });
        input.addEventListener('keydown', function (event) {
            var open = !$('#sq-suggestions').hidden;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!open) { return; }
                event.preventDefault();
                var step = event.key === 'ArrowDown' ? 1 : -1;
                // cycles through -1 (the typed text) and every suggestion
                suggest.active = (suggest.active + 1 + step + suggest.items.length + 1) % (suggest.items.length + 1) - 1;
                drawSuggestions();
            } else if (event.key === 'Enter' && open && suggest.active >= 0) {
                event.preventDefault();
                pickSuggestion(suggest.active);
            } else if (event.key === 'Escape' && open) {
                closeSuggestions();
            }
        });
        input.addEventListener('blur', closeSuggestions);
        // mousedown, not click: it fires before the input's blur closes the list.
        $('#sq-suggestions').addEventListener('mousedown', function (event) {
            var item = event.target.closest('[data-index]');
            event.preventDefault();
            if (item) { pickSuggestion(Number(item.dataset.index)); }
        });
    }

    function fetchSuggestions() {
        var text = $('#sq-address').value.trim();
        var seq = ++suggest.seq;
        if (suggest.off || text.length < 3 || document.activeElement !== $('#sq-address')) { closeSuggestions(); return; }
        if (!suggest.token) { suggest.token = new google.maps.places.AutocompleteSessionToken(); }
        google.maps.places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
            input: text,
            sessionToken: suggest.token,
            includedRegionCodes: ['us'],
            includedPrimaryTypes: ['street_address', 'premise', 'subpremise']
        }).then(function (response) {
            if (seq !== suggest.seq) { return; }
            suggest.items = (response.suggestions || []).map(function (s) { return s.placePrediction; }).filter(Boolean);
            suggest.active = -1;
            drawSuggestions();
        }).catch(function () {
            // Places (New) not enabled on the key: stop asking, the server geocode remains.
            suggest.off = true;
            closeSuggestions();
        });
    }

    function drawSuggestions() {
        var list = $('#sq-suggestions');
        list.textContent = '';
        suggest.items.forEach(function (prediction, index) {
            var li = document.createElement('li');
            li.className = 'sq-suggestion' + (index === suggest.active ? ' is-active' : '');
            li.id = 'sq-suggestion-' + index;
            li.dataset.index = index;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', index === suggest.active ? 'true' : 'false');
            var main = document.createElement('span');
            main.className = 'sq-suggestion-main';
            main.textContent = prediction.mainText ? prediction.mainText.text : prediction.text.text;
            li.appendChild(main);
            if (prediction.secondaryText && prediction.secondaryText.text) {
                var sub = document.createElement('span');
                sub.className = 'sq-suggestion-sub';
                sub.textContent = prediction.secondaryText.text;
                li.appendChild(sub);
            }
            list.appendChild(li);
        });
        if (suggest.items.length) {
            var credit = document.createElement('li');
            credit.className = 'sq-suggestions-credit';
            credit.setAttribute('aria-hidden', 'true');
            credit.textContent = 'Powered by Google';
            list.appendChild(credit);
        }
        list.hidden = !suggest.items.length;
        var input = $('#sq-address');
        input.setAttribute('aria-expanded', suggest.items.length ? 'true' : 'false');
        if (suggest.active >= 0) { input.setAttribute('aria-activedescendant', 'sq-suggestion-' + suggest.active); }
        else { input.removeAttribute('aria-activedescendant'); }
    }

    function closeSuggestions() {
        suggest.seq++; // a reply still in flight must not reopen the list
        suggest.items = [];
        suggest.active = -1;
        drawSuggestions();
    }

    function pickSuggestion(index) {
        var prediction = suggest.items[index];
        if (!prediction) { return; }
        var input = $('#sq-address');
        input.value = prediction.text.text;
        closeSuggestions();
        suggest.token = null; // fetchFields below ends the billing session
        var place = prediction.toPlace();
        place.fetchFields({ fields: ['formattedAddress', 'location', 'addressComponents'] }).then(function () {
            if (!place.location) { throw new Error('no location'); }
            var parts = addressParts(place.addressComponents);
            input.value = place.formattedAddress;
            setPlace({
                lat: place.location.lat(), lng: place.location.lng(),
                address: place.formattedAddress, city: parts.city, state: parts.state, zip: parts.zip
            });
        }).catch(function () {
            // Fall back to the server geocode of the picked text.
            $('#sq-address-form').requestSubmit();
        });
    }

    function onAddressSubmit(event) {
        event.preventDefault();
        var text = $('#sq-address').value.trim();
        if (text.length < 5) { showAddressError('Enter your full street address.'); return; }
        if (state.place && state.place.address === text) { render(); return; }
        busy(true);
        api(cfg.routes.geocode + '?address=' + encodeURIComponent(text), null, 'GET').then(function (data) {
            busy(false);
            if (!data._ok || !data.ok) { showAddressError(firstError(data)); return; }
            $('#sq-address').value = data.address;
            setPlace({ lat: data.lat, lng: data.lng, address: data.address, city: data.city, state: data.state, zip: data.zip });
        });
    }

    // ---------- step 2: roof ----------
    function enterRoof() {
        if (state.roof.mode === 'manual') { restoreDrawing(); render(); return; }
        if (state.roof.insights) { render(); return; }

        $('#sq-roof-loading').hidden = false;
        api(cfg.routes.roof + '?lat=' + state.place.lat + '&lng=' + state.place.lng, null, 'GET').then(function (data) {
            $('#sq-roof-loading').hidden = true;
            if (data._ok && data.ok) {
                state.roof.insights = data;
                state.roof.mode = 'solar_api';
            } else {
                state.roof.mode = 'manual';
                state.roof.why = data._status === 429
                    ? firstError(data) + ' Meanwhile you can outline your roof yourself.'
                    : 'We do not have detailed imagery of this roof yet, so please trace it on the map. It takes about a minute.';
            }
            save();
            render();
        });
    }

    function renderRoof() {
        var auto = state.roof.mode === 'solar_api' && state.roof.insights;
        var loading = state.roof.mode === 'solar_api' && !state.roof.insights;
        $('#sq-roof-loading').hidden = !loading;
        $('#sq-roof-auto').hidden = !auto;
        $('#sq-roof-manual').hidden = state.roof.mode !== 'manual';

        if (auto) {
            var ins = state.roof.insights;
            $('#sq-roof-stats').innerHTML =
                stat(num(ins.max_panels), 'panels fit') +
                stat(num(ins.usable_area_sqft) + ' ft²', 'usable roof') +
                stat(num(ins.sunshine_hours), 'sun hours / year') +
                stat(ins.imagery_date ? ins.imagery_date : '-', 'imagery date');
        }
        if (state.roof.mode === 'manual') {
            $('#sq-manual-why').textContent = state.roof.why || 'Trace the parts of your roof where panels can go.';
            $('#sq-auto-back').hidden = !state.roof.insights;
            renderManualStats();
        }
    }

    function stat(value, label) {
        return '<div class="sq-stat"><strong>' + esc(value) + '</strong><span>' + esc(label) + '</span></div>';
    }

    function manualArea() {
        if (!mapsReady) { return 0; }
        return drawn.reduce(function (sum, polygon) { return sum + google.maps.geometry.spherical.computeArea(polygon.getPath()); }, 0);
    }

    function renderManualStats() {
        var area = manualArea();
        var panels = Math.floor(area * cfg.energy.usable_roof_share / cfg.energy.panel_footprint_m2);
        $('#sq-manual-stats').innerHTML =
            stat(drawn.length, drawn.length === 1 ? 'roof section' : 'roof sections') +
            stat(num(area * 10.7639) + ' ft²', 'outlined') +
            stat('~' + num(panels), 'panels fit');
        $('#sq-manual-continue').disabled = panels < 1;
    }

    function onMapClick(event) {
        if (state.step !== 'roof' || state.roof.mode !== 'manual') { return; }
        drawingPath.push(event.latLng);
        redrawInProgress();
    }

    function redrawInProgress() {
        if (!drawingShape) {
            drawingShape = new google.maps.Polyline({ map: map, clickable: false, strokeColor: '#fbbf24', strokeWeight: 3 });
        }
        drawingShape.setPath(drawingPath);
        if (drawingPath.length === 1 && !firstPointMarker) {
            firstPointMarker = new google.maps.Marker({
                map: map, position: drawingPath[0], title: 'Close this section',
                icon: { path: google.maps.SymbolPath.CIRCLE, scale: 7, fillColor: '#fbbf24', fillOpacity: 1, strokeColor: '#111827', strokeWeight: 2 }
            });
            firstPointMarker.addListener('click', finishSection);
        }
        if (!drawingPath.length && firstPointMarker) { firstPointMarker.setMap(null); firstPointMarker = null; }
        updateHint();
    }

    function finishSection() {
        if (drawingPath.length < 3) { updateHint('A roof section needs at least 3 corners.'); return; }
        addPolygon(drawingPath);
        drawingPath = [];
        redrawInProgress();
        syncPolygons();
    }

    function addPolygon(path) {
        var polygon = new google.maps.Polygon({
            map: map, paths: path, editable: true,
            strokeColor: '#fbbf24', strokeWeight: 2, fillColor: '#fbbf24', fillOpacity: 0.25
        });
        var path0 = polygon.getPath();
        ['set_at', 'insert_at', 'remove_at'].forEach(function (name) { path0.addListener(name, syncPolygons); });
        drawn.push(polygon);
    }

    function syncPolygons() {
        state.roof.polygons = drawn.map(function (polygon) {
            return polygon.getPath().getArray().map(function (point) { return { lat: point.lat(), lng: point.lng() }; });
        });
        state.estimate = null;
        save();
        renderManualStats();
        updateHint();
    }

    function restoreDrawing() {
        if (!mapsReady || drawn.length || !state.roof.polygons.length) { return; }
        state.roof.polygons.forEach(function (path) { addPolygon(path); });
    }

    function clearDrawing() {
        drawn.forEach(function (polygon) { polygon.setMap(null); });
        drawn = [];
        drawingPath = [];
        if (drawingShape) { drawingShape.setMap(null); drawingShape = null; }
        if (firstPointMarker) { firstPointMarker.setMap(null); firstPointMarker = null; }
    }

    function updateHint(message) {
        var hint = $('#sq-map-hint');
        var manual = state.step === 'roof' && state.roof.mode === 'manual';
        if (!manual) { hint.hidden = true; return; }
        hint.hidden = false;
        hint.textContent = message || (drawingPath.length
            ? (drawingPath.length < 3 ? 'Keep clicking the roof corners…' : 'Click the first point or "Finish section" to close it.')
            : (drawn.length ? 'Drag the corners to adjust, or click to start another section.' : 'Click a corner of your roof to start.'));
    }

    // ---------- panels on the map ----------
    function buildPanels() {
        var ins = state.roof.insights;
        if (!mapsReady || !ins || panelShapes.length) { return; }
        var w = ins.panel.width_m / 2, h = ins.panel.height_m / 2;
        panelShapes = ins.panels.map(function (p) {
            var segment = ins.segments[p[3]] || { azimuth: 0 };
            var center = new google.maps.LatLng(p[0], p[1]);
            var turn = (p[2] ? 90 : 0) + segment.azimuth;
            var corners = [[w, h], [w, -h], [-w, -h], [-w, h]].map(function (xy) {
                return google.maps.geometry.spherical.computeOffset(center, Math.sqrt(xy[0] * xy[0] + xy[1] * xy[1]), Math.atan2(xy[1], xy[0]) * 180 / Math.PI + turn);
            });
            return new google.maps.Polygon({
                paths: corners, clickable: false,
                strokeColor: '#c7d2fe', strokeOpacity: 0.9, strokeWeight: 1, fillColor: '#1e3a8a', fillOpacity: 0.88
            });
        });
    }

    var PANEL_USED = { strokeColor: '#c7d2fe', strokeOpacity: 0.9, strokeWeight: 1, fillColor: '#1e3a8a', fillOpacity: 0.88 };
    var PANEL_SPARE = { strokeColor: '#1e3a8a', strokeOpacity: 0.9, strokeWeight: 1, fillColor: '#bfdbfe', fillOpacity: 0.45 };

    /**
     * The first `count` panels solid. With `spare`, the rest of what fits is
     * outlined, so the roof looks the same as on the roof step.
     */
    function showPanels(count, spare) {
        buildPanels();
        panelShapes.forEach(function (shape, i) {
            var used = i < count;
            shape.setOptions(used ? PANEL_USED : PANEL_SPARE);
            shape.setMap(used || spare ? map : null);
        });
    }

    function clearPanels() {
        panelShapes.forEach(function (shape) { shape.setMap(null); });
        panelShapes = [];
    }

    function syncMapOverlays() {
        if (!mapsReady) { return; }
        var step = state.step;
        var auto = state.roof.mode === 'solar_api' && state.roof.insights;

        if (marker) { marker.setMap(step === 'address' || (step === 'roof' && auto) ? map : null); }

        var panels = 0, spare = false;
        if (auto) {
            if (step === 'roof') { panels = state.roof.insights.max_panels; }
            if (['solar', 'review'].indexOf(step) >= 0 && state.estimate) { panels = state.estimate.system.panels; spare = true; }
        }
        if (auto || panelShapes.length) { showPanels(panels, spare); }

        var showDrawn = state.roof.mode === 'manual' && ['roof', 'solar', 'review'].indexOf(step) >= 0;
        if (showDrawn) { restoreDrawing(); }
        drawn.forEach(function (polygon) {
            polygon.setMap(showDrawn ? map : null);
            polygon.setEditable(step === 'roof');
        });
        // An unfinished outline (line + its yellow first corner) belongs to drawing only.
        var drawing = step === 'roof' && state.roof.mode === 'manual';
        if (drawingShape) { drawingShape.setMap(drawing ? map : null); }
        if (firstPointMarker) { firstPointMarker.setMap(drawing ? map : null); }
        $('#sq-draw-toolbar').hidden = !(step === 'roof' && state.roof.mode === 'manual');
        map.setOptions({ draggableCursor: step === 'roof' && state.roof.mode === 'manual' ? 'crosshair' : null });
        updateHint();

        if (state.place && step !== 'address' && map.getZoom() < 18) {
            map.setCenter({ lat: state.place.lat, lng: state.place.lng });
            map.setZoom(20);
        }
    }

    // ---------- step 3: your home ----------
    function renderHome() {
        var form = $('#sq-home-form');
        ['first_name', 'last_name', 'email', 'phone', 'utility_company_id'].forEach(function (name) {
            var input = form.elements[name];
            if (input && document.activeElement !== input) { input.value = state.home[name] || ''; }
        });
        $('#sq-bill').value = Math.min(1000, state.home.monthly_bill);
        if (document.activeElement !== $('#sq-bill-input')) { $('#sq-bill-input').value = state.home.monthly_bill; }
        $('#sq-dayshare').value = state.home.day_share;
        renderDayNight();
        renderBillHint();
        renderBillUpload();
    }

    // ---------- step 3: upload your bill ----------
    /** The token of an uploaded bill the estimate is sized from, else null. */
    function billToken() {
        var bill = state.home.bill;
        return bill && bill.summary && bill.summary.usable ? bill.token : null;
    }

    function renderBillUpload() {
        var box = $('#sq-billup');
        if (!box) { return; }
        var bill = state.home.bill;
        var usable = !!billToken();
        $('#sq-billup-reading').hidden = !billReading;
        $('#sq-billup-pick').hidden = billReading || usable;
        $('#sq-billup-result').hidden = billReading || !usable;
        $('#sq-bill-manual').hidden = usable && !billReading;
        var error = $('#sq-billup-error');
        var message = !billReading && bill && bill.summary && !bill.summary.usable ? bill.summary.message : '';
        error.textContent = message || '';
        error.hidden = !message;
        if (usable && !billReading) { $('#sq-billup-result').innerHTML = billCard(bill.summary); }
    }

    function billCard(b) {
        var months = b.months || [];
        var basis = b.basis === 'history_12' ? 'Based on the last 12 months shown on your bill.'
            : b.basis === 'history_partial' ? 'Based on the ' + months.length + ' months shown on your bill, averaged over a year.'
            : 'Your bill shows no usage history, so this is from one billing period and may run high or low for the season.';
        var bars = '';
        if (months.length >= 3) {
            var max = Math.max.apply(null, months.map(function (m) { return m.kwh; })) || 1;
            var names = ['J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'];
            bars = '<div class="sq-billup-bars" aria-hidden="true">' + months.map(function (m) {
                return '<i style="height:' + Math.max(4, Math.round(m.kwh / max * 100)) + '%" title="' + esc(m.month + ': ' + num(m.kwh) + ' kWh') + '"></i>';
            }).join('') + '</div><div class="sq-billup-months" aria-hidden="true">' + months.map(function (m) {
                return '<span>' + names[Number(m.month.slice(5, 7)) - 1] + '</span>';
            }).join('') + '</div>';
        }
        return '<div class="sq-billup-head"><strong>✓ Read from your ' + esc(b.utility_name || 'electric') + ' bill</strong>' +
            (b.rate_plan ? '<span class="sq-billup-sub">Rate plan ' + esc(b.rate_plan) + '</span>' : '') + '</div>' +
            '<div class="sq-billup-figs">' +
            '<div><b>' + num(b.annual_kwh) + ' kWh</b><span>Yearly use</span></div>' +
            '<div><b>' + money(b.monthly_bill) + '</b><span>Average monthly bill</span></div>' +
            '<div><b>$' + Number(b.rate).toFixed(2) + '</b><span>per kWh' + (b.rate_source === 'bill' ? ' on your bill' : ' (typical)') + '</span></div>' +
            '</div>' + bars +
            '<p class="sq-hint">' + esc(basis) + '</p>' +
            '<div class="sq-billup-actions">' +
            '<button type="button" class="sq-btn sq-btn-link sq-btn-sm" data-action="bill-replace">Use a different bill</button>' +
            '<button type="button" class="sq-btn sq-btn-link sq-btn-sm" data-action="bill-remove">Enter my bill amount instead</button>' +
            '</div>';
    }

    function uploadBill(file) {
        var error = $('#sq-billup-error');
        var fail = function (message) { error.textContent = message; error.hidden = false; };
        if (!file) { return; }
        if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') { fail('Please upload your bill as a PDF.'); return; }
        if (cfg.billMaxKb && file.size > cfg.billMaxKb * 1024) { fail('That file is too large. Upload a PDF under ' + Math.round(cfg.billMaxKb / 1024) + ' MB.'); return; }

        var form = new FormData();
        form.append('bill', file);
        billReading = true;
        renderBillUpload();
        fetch(cfg.routes.bill, {
            method: 'POST', body: form, credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (response.status === 429) { data = { message: 'You have uploaded several bills already. Please enter your monthly bill below, or try again tomorrow.' }; }
                if (response.status === 419) { data = { message: 'This page has expired. Please reload it.' }; }
                if (response.status === 413) { data = { message: 'That file is too large.' }; }
                data._ok = response.ok;
                return data;
            });
        }).catch(function () {
            return { _ok: false, message: 'Could not reach the server. Check your connection and try again.' };
        }).then(function (data) {
            billReading = false;
            if (!data._ok || !data.ok) {
                state.home.bill = null;
                renderBillUpload();
                fail(firstError(data));
                return;
            }
            state.home.bill = { token: data.token, summary: data.summary };
            var b = data.summary;
            if (b.usable) {
                state.home.monthly_bill = Math.max(10, Math.round(b.monthly_bill));
                if (b.utility_company_id && $('#sq-utility option[value="' + b.utility_company_id + '"]')) {
                    state.home.utility_company_id = String(b.utility_company_id);
                    $('#sq-utility').value = state.home.utility_company_id;
                }
            }
            save();
            renderHome();
        });
    }

    function currentRate() {
        var option = $('#sq-utility').selectedOptions[0];
        return Number(option && option.dataset.rate) || cfg.defaultRate;
    }

    function renderBillHint() {
        var rate = currentRate();
        var kwh = state.home.monthly_bill / rate;
        $('#sq-bill-kwh').textContent = 'About ' + num(kwh) + ' kWh a month at ~$' + rate.toFixed(2) + '/kWh.';
    }

    function renderDayNight() {
        var day = Number(state.home.day_share);
        var box = $('#sq-daynight');
        box.style.setProperty('--day', day + '%');
        $('#sq-day-pct').textContent = day + '%';
        $('#sq-night-pct').textContent = (100 - day) + '%';
        $$('.sq-preset').forEach(function (button) { button.classList.toggle('is-active', Number(button.dataset.day) === day); });
    }

    function onHomeSubmit(event) {
        event.preventDefault();
        var form = event.target;
        var home = state.home;
        ['first_name', 'last_name', 'email', 'phone', 'utility_company_id'].forEach(function (name) { home[name] = form.elements[name].value.trim(); });
        var digits = home.phone.replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '');
        var error = '';
        if (!home.first_name || !home.last_name) { error = 'Please enter your first and last name.'; }
        else if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(home.email)) { error = 'Please enter a valid email address.'; }
        else if (digits.length !== 10) { error = 'Please enter a 10-digit US phone number.'; }
        else if (!(home.monthly_bill >= 10)) { error = 'Please enter your monthly electric bill.'; }
        var box = $('#sq-home-error');
        box.textContent = error;
        box.hidden = !error;
        if (error) { return; }
        save();

        busy(true);
        state.estimate = null;
        persist('details').then(function (ok) {
            if (!ok) { busy(false); return; }
            fetchEstimate().then(function (data) {
                busy(false);
                if (data && data._ok) { goto('solar'); }
            });
        });
    }

    /** Saves the quote; resolves true when it worked. */
    function persist(stage) {
        var home = Object.assign({}, state.home);
        delete home.bill;
        var body = choices(Object.assign(home, {
            stage: stage,
            token: state.token,
            address: state.place.address,
            city: state.place.city, state: state.place.state, zip: state.place.zip,
            message: state.message || null,
            website: $('#sq-website').value
        }));
        return api(cfg.routes.save, body).then(function (data) {
            if (!data._ok || !data.ok) {
                var target = stage === 'details' ? $('#sq-home-error') : $('#sq-submit-error');
                if (target) { target.textContent = firstError(data); target.hidden = false; } else { alert(firstError(data)); }
                return false;
            }
            state.token = data.token;
            state.reference = data.reference;
            save();
            return true;
        });
    }

    // ---------- step 4: solar ----------
    function renderSolar() {
        var e = state.estimate;
        if (!e) { $('#sq-coverage-options').innerHTML = loadingRow(); return; }
        var used = Math.min(100, Math.round(e.system.panels / e.roof.max_panels * 100));
        $('#sq-roofbar').innerHTML =
            '<div class="sq-roofbar-text"><strong>' + e.system.panels + '</strong><span>/' + e.roof.max_panels + '</span> panels on your roof</div>' +
            '<div class="sq-bar"><i style="width:' + used + '%"></i></div>';

        $('#sq-solar-metrics').innerHTML =
            metric(num(e.system.kw, 2) + ' kW', 'System size', e.system.panels + ' x ' + num(e.equipment.module.watts) + ' W panels') +
            metric(num(e.system.production_kwh) + ' kWh', 'Yearly production', 'Your home uses ~' + num(e.usage.annual_kwh) + ' kWh/yr') +
            metric(e.system.covers_percent + '%', 'Of your electricity', bar(e.system.covers_percent)) +
            metric(money(e.savings.new_monthly_bill) + '/mo', 'Estimated new bill', 'down from ' + money(e.usage.monthly_bill));

        $('#sq-coverage-options').innerHTML = e.coverage.map(function (option) {
            var selected = option.key === state.coverage;
            var sub = option.fits
                ? option.panels + ' panels · ' + num(option.kw, 2) + ' kW · covers ' + option.covers_percent + '%'
                : 'Needs ' + option.needed_panels + ' panels - your roof fits ' + e.roof.max_panels;
            return '<button type="button" class="sq-option' + (selected ? ' is-selected' : '') + '" data-coverage="' + esc(option.key) + '"' + (option.fits ? '' : ' disabled') + '>' +
                '<span class="sq-option-main"><strong>' + esc(option.label) + '</strong><small>' + esc(sub) + '</small></span>' +
                '<span class="sq-option-price">' + (option.fits ? shortMoney(option.total) : 'Exceeds roof') + '</span></button>';
        }).join('');
    }

    function metric(value, label, foot) {
        return '<div class="sq-metric"><span class="sq-metric-label">' + esc(label) + '</span><strong>' + esc(value) + '</strong><span class="sq-metric-foot">' + foot + '</span></div>';
    }

    function bar(percent) { return '<span class="sq-bar"><i style="width:' + Math.min(100, percent) + '%"></i></span>'; }

    function loadingRow() { return '<div class="sq-loading"><span class="sq-spinner"></span> Working out your system…</div>'; }

    // ---------- step 5: battery ----------
    function renderBattery() {
        var e = state.estimate;
        if (!e) { $('#sq-battery-tiers').innerHTML = loadingRow(); $('#sq-battery-detail').innerHTML = ''; return; }
        var tiers = e.battery_tiers;
        var tier = tiers.filter(function (t) { return t.key === state.battery; })[0] || tiers[0];
        var biggest = Math.max.apply(null, tiers.map(function (t) { return t.capacity_kwh; }).concat([1]));
        var everything = tiers[tiers.length - 1].stays_on;

        var capacityNote = tier.units
            ? tier.units + ' x ' + esc(tier.battery_label) + ' (' + num(tier.unit_kwh, 1) + ' kWh each)'
            : 'No battery';
        var included = tier.included_units && tier.key === 'none'
            ? '<p class="sq-note">Your ' + esc(e.equipment.inverter.name) + ' system already includes ' + tier.included_units + ' ' + esc(tier.battery_label) + '.</p>' : '';

        $('#sq-battery-detail').innerHTML =
            '<div class="sq-card sq-battery-card">' +
                '<div class="sq-battery-head"><span class="sq-metric-label">Selected</span><span class="sq-pill">' + esc(tier.label) + '</span></div>' +
                '<div class="sq-battery-gauge"><i style="width:' + Math.round(tier.capacity_kwh / biggest * 100) + '%"></i><b></b></div>' +
                '<p class="sq-battery-kwh">' + num(tier.capacity_kwh, 1) + ' kWh storage</p>' +
                '<p class="sq-muted">' + capacityNote + '</p>' + included +
                '<p class="sq-battery-price">' + (tier.price ? '+ ' + money(tier.price) : (tier.units ? 'Included' : '$0')) + (tier.price_missing ? ' <small>(some prices confirmed at the site visit)</small>' : '') + '</p>' +
            '</div>' +
            '<div class="sq-battery-side">' +
                '<div class="sq-card"><span class="sq-metric-label">In an outage, runs for</span>' +
                    (tier.runtime_whole_h > 0
                        ? '<div class="sq-runtime"><div><strong>~' + num(tier.runtime_essentials_h) + ' hrs</strong><span>essentials only</span></div><div><strong>~' + num(tier.runtime_whole_h, 1) + ' hrs</strong><span>whole home</span></div></div>'
                        : '<p class="sq-muted">No outage backup - your home goes dark when the grid does.</p>') +
                    '<p class="sq-hint">' + esc(tier.blurb) + '</p></div>' +
                '<div class="sq-card"><span class="sq-metric-label">What stays on</span><div class="sq-chips">' +
                    everything.map(function (item) { return '<span class="sq-chip' + (tier.stays_on.indexOf(item) >= 0 ? ' is-on' : '') + '">' + esc(item) + '</span>'; }).join('') +
                '</div></div>' +
            '</div>';

        $('#sq-battery-tiers').innerHTML = tiers.map(function (t) {
            var selected = t.key === tier.key;
            return '<button type="button" class="sq-tier' + (selected ? ' is-selected' : '') + '" data-battery="' + esc(t.key) + '">' +
                '<span class="sq-tier-top"><span class="sq-radio"></span><strong>' + esc(t.label) + '</strong><span class="sq-tier-price">' + (t.price ? '+' + shortMoney(t.price) : (t.units ? 'Included' : '$0')) + '</span></span>' +
                '<span class="sq-tier-kwh">' + (t.capacity_kwh ? num(t.capacity_kwh, 1) + ' kWh · ' + t.units + (t.units === 1 ? ' battery' : ' batteries') : 'Solar only') + '</span>' +
                (t.capped ? '<span class="sq-tier-note">Our largest online option - ask us for more</span>' : '') +
                '</button>';
        }).join('');
    }

    // ---------- step 6: review ----------
    function renderReview() {
        var e = state.estimate;
        $$('.sq-tab').forEach(function (tab) { tab.classList.toggle('is-active', tab.dataset.tab === state.tab); });
        $$('.sq-tab-panel').forEach(function (panel) { panel.hidden = panel.dataset.panel !== state.tab; });
        if (!e) { $('#sq-tab-summary').innerHTML = loadingRow(); $('#sq-quote-card').innerHTML = ''; return; }

        $('#sq-tab-summary').innerHTML = renderSummary(e);
        $('#sq-tab-savings').innerHTML = renderSavings(e);
        $('#sq-tab-financing').innerHTML = renderFinancing(e);
        $('#sq-tab-details').innerHTML = renderDetails(e);
        renderQuoteCard(e);
    }

    function renderSummary(e) {
        var coverage = e.coverage.filter(function (c) { return c.key === e.selected_coverage; })[0] || {};
        var tier = e.battery_tiers.filter(function (t) { return t.key === e.selected_battery; })[0] || {};
        var tags = { panels: coverage.label, battery: tier.label, system: e.equipment.inverter.name };
        var svg = function (d) { return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>'; };
        var icons = {
            panels: svg('<path d="M3 6h18l-2 12H5z"/><path d="M4 12h16M9 6l-1 12M15 6l1 12"/>'),
            system: svg('<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>'),
            battery: svg('<rect x="3" y="7" width="16" height="10" rx="2"/><path d="M21 11v2M7 10v4M11 10v4"/>'),
            backup: svg('<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>')
        };

        var lines = e.price.lines.map(function (line) {
            return '<div class="sq-line"><span class="sq-line-icon" aria-hidden="true">' + (icons[line.key] || '•') + '</span>' +
                '<div class="sq-line-main"><strong>' + esc(line.label) + (tags[line.key] ? ' <span class="sq-tag">' + esc(tags[line.key]) + '</span>' : '') + '</strong>' +
                '<small>' + esc(line.detail) + '</small></div><span class="sq-line-amount">' + money(line.amount) + '</span></div>';
        }).join('');

        var inverterOptions = e.choices.inverters.map(function (inv) {
            return '<option value="' + inv.id + '"' + (inv.id === e.equipment.inverter.id ? ' selected' : '') + '>' + esc(inv.name) + '</option>';
        }).join('');
        var moduleOptions = e.choices.modules.map(function (mod) {
            return '<option value="' + mod.id + '"' + (mod.id === e.equipment.module.id ? ' selected' : '') + '>' + esc(mod.name) + ' - ' + num(mod.watts) + ' W</option>';
        }).join('');

        return '<div class="sq-lines">' + lines + '</div>' +
            '<div class="sq-total-row"><span>Estimated price</span><strong>' + money(e.price.low) + ' - ' + money(e.price.high) + '</strong></div>' +
            '<div class="sq-equipment"><h4>Equipment</h4><div class="sq-grid-2">' +
                '<label class="sq-field"><span class="sq-label">Inverter system</span><select class="sq-input" data-choice="inverter">' + inverterOptions + '</select></label>' +
                '<label class="sq-field"><span class="sq-label">Solar panel</span><select class="sq-input" data-choice="module">' + moduleOptions + '</select></label>' +
            '</div><p class="sq-hint">' + money(e.price.per_watt * 1000) + ' per kW installed ($' + e.price.per_watt.toFixed(2) + '/W).</p></div>';
    }

    function renderSavings(e) {
        var s = e.savings;
        var total = Math.max(1, s.self_used_kwh + s.battery_kwh + s.exported_kwh);
        var pct = function (v) { return (v / total * 100).toFixed(1) + '%'; };
        return '<div class="sq-metrics sq-metrics-3">' +
                metric(money(s.year1), 'Saved in year one', money(s.monthly) + ' a month') +
                metric(money(s.lifetime), 'Saved over ' + s.years + ' years', 'with ' + num(s.escalation_percent, 1) + '% yearly rate rises') +
                metric(s.payback_years ? s.payback_years + ' years' : '25+ years', 'Pays for itself in', 'paying cash') +
            '</div>' +
            '<div class="sq-billcompare"><div><span>Bill today</span><strong>' + money(e.usage.monthly_bill) + '<small>/mo</small></strong></div><span class="sq-arrow">→</span><div><span>Estimated bill with solar</span><strong>' + money(s.new_monthly_bill) + '<small>/mo</small></strong></div></div>' +
            '<h4 class="sq-h4">Where your solar goes each year</h4>' +
            '<div class="sq-flow"><i class="f-self" style="width:' + pct(s.self_used_kwh) + '"></i><i class="f-batt" style="width:' + pct(s.battery_kwh) + '"></i><i class="f-exp" style="width:' + pct(s.exported_kwh) + '"></i></div>' +
            '<ul class="sq-legend">' +
                '<li><i class="f-self"></i>Used as it is made <b>' + num(s.self_used_kwh) + ' kWh</b></li>' +
                '<li><i class="f-batt"></i>Stored for the evening <b>' + num(s.battery_kwh) + ' kWh</b></li>' +
                '<li><i class="f-exp"></i>Sent to the grid (~$' + s.export_rate.toFixed(2) + '/kWh) <b>' + num(s.exported_kwh) + ' kWh</b></li>' +
            '</ul>' +
            '<p class="sq-hint">Also avoids about ' + num(s.co2_tons_per_year, 1) + ' tons of CO₂ a year. Savings are estimates from your bill and typical rates; your utility\'s tariff and fixed charges decide the real figure.</p>';
    }

    function renderFinancing(e) {
        var f = e.finance;
        var rows = f.options.map(function (option, i) {
            var plans = option.plans.map(function (p) {
                return '<li>' + p.years + ' years at ' + num(p.apr_percent, 2) + '% APR - <b>' + money(p.monthly) + '/mo</b></li>';
            }).join('');
            return '<details class="sq-fin"' + (i === 0 ? ' open' : '') + '><summary><span class="sq-fin-name">' + esc(option.name) + '</span>' +
                '<span class="sq-fin-best">from <b>' + money(option.best.monthly) + '/mo</b><small>' + option.best.years + ' yrs · ' + num(option.best.apr_percent, 2) + '% APR</small></span></summary>' +
                '<ul>' + plans + '</ul></details>';
        }).join('');
        return '<div class="sq-cash"><span>Pay cash</span><strong>' + money(f.cash) + '</strong></div>' +
            (rows ? '<h4 class="sq-h4">Or finance it</h4>' + rows : '<p class="sq-muted">Financing options are discussed at your site visit.</p>') +
            '<p class="sq-hint">Monthly payments are estimates for illustration, before credit approval, and include lender fees. Your advisor will confirm the exact terms.</p>';
    }

    function renderDetails(e) {
        var u = e.usage, s = e.system, r = e.roof;
        var row = function (label, value) { return '<div class="sq-drow"><span>' + esc(label) + '</span><b>' + esc(value) + '</b></div>'; };
        return '<h4 class="sq-h4">Usage</h4>' +
            row('Utility', u.utility || 'Not specified') +
            (u.source === 'bill' ? row('Usage from', 'Your uploaded bill') : '') +
            row('Electricity rate used', '$' + u.rate.toFixed(2) + ' / kWh') +
            row('Monthly bill', money(u.monthly_bill)) +
            row('Monthly use', num(u.monthly_kwh) + ' kWh') +
            row('Yearly use', num(u.annual_kwh) + ' kWh') +
            row('Day / night split', u.day_share + '% day / ' + (100 - u.day_share) + '% night') +
            row('Daily use (day / night)', num(u.day_kwh, 1) + ' / ' + num(u.night_kwh, 1) + ' kWh') +
            '<h4 class="sq-h4">System</h4>' +
            row('Panels', s.panels + ' x ' + e.equipment.module.name) +
            row('System size', num(s.kw, 2) + ' kW DC') +
            row('Yearly production', num(s.production_kwh) + ' kWh') +
            row('Production per kW', num(s.kwh_per_kw) + ' kWh / kW / year') +
            row('Share of your use', s.covers_percent + '%') +
            row('Roof used', s.panels + ' of ' + r.max_panels + ' possible panels') +
            '<h4 class="sq-h4">Roof</h4>' +
            row('Measured by', r.source === 'solar_api' ? 'Satellite imagery (Google Solar API)' : 'Your outline') +
            row('Roof area', num(r.roof_area_sqft) + ' ft²') +
            row('Area usable for panels', num(r.usable_area_sqft) + ' ft²') +
            (r.sunshine_hours ? row('Sunshine', num(r.sunshine_hours) + ' hours / year') : '') +
            (r.imagery_date ? row('Imagery', r.imagery_date + (r.imagery_quality ? ' (' + r.imagery_quality.toLowerCase() + ' quality)' : '')) : '');
    }

    function renderQuoteCard(e) {
        var best = e.finance.options[0];
        var card = $('#sq-quote-card');
        var focused = document.activeElement && document.activeElement.id === 'sq-message';
        if (focused) { return; }
        card.innerHTML =
            '<div class="sq-quote-top"><span class="sq-metric-label">Your solar estimate</span>' +
                '<div class="sq-quote-range">' + shortMoney(e.price.low) + ' - ' + shortMoney(e.price.high) + '</div>' +
                (best ? '<div class="sq-quote-monthly">or from <b>' + money(best.best.monthly) + '/mo</b> with ' + esc(best.name) + '</div>' : '') +
                '<span class="sq-pill sq-pill-soft">Estimated range</span>' +
            '</div>' +
            '<div class="sq-quote-lines">' + e.price.lines.map(function (line) {
                return '<div><span>' + esc(line.label) + (line.key === 'panels' ? ' (' + e.system.panels + ')' : '') + '</span><b>' + money(line.amount) + '</b></div>';
            }).join('') + '</div>' +
            '<div class="sq-quote-foot">' +
                '<strong>Ready to go solar?</strong>' +
                '<p class="sq-muted">Book a free site visit. An engineer checks your roof, electrical panel and shading, and sends a final proposal.</p>' +
                '<label class="sq-label" for="sq-message">Anything we should know? (optional)</label>' +
                '<textarea id="sq-message" class="sq-input" rows="2" maxlength="2000" placeholder="Best time to call, roof age, EV plans…">' + esc(state.message || '') + '</textarea>' +
                '<p class="sq-error" id="sq-submit-error" hidden></p>' +
                '<button type="button" class="sq-btn sq-btn-primary sq-btn-block" data-action="submit">Book my free site visit</button>' +
            '</div>';
    }

    function submitQuote() {
        busy(true);
        persist('submit').then(function (ok) {
            busy(false);
            if (!ok) { return; }
            // The quote is filed: forget it, so a reload starts a new one.
            var reference = state.reference;
            clearDrawing();
            clearPanels();
            try { sessionStorage.removeItem(STORE); } catch (e) { /* ignore */ }
            state = fresh();
            state.reference = reference;
            state.step = 'done';
            render();
        });
    }

    // ---------- events ----------
    document.addEventListener('click', function (event) {
        var target = event.target.closest('[data-action], [data-coverage], [data-battery], [data-tab], [data-step-dot], .sq-preset');
        if (!target) { return; }

        if (target.dataset.coverage) {
            if (target.dataset.coverage !== state.coverage) { state.coverage = target.dataset.coverage; fetchEstimate(); }
            return;
        }
        if (target.dataset.battery) {
            if (target.dataset.battery !== state.battery) { state.battery = target.dataset.battery; fetchEstimate(); }
            return;
        }
        if (target.dataset.tab) {
            state.tab = target.dataset.tab;
            save();
            render();
            return;
        }
        if (target.dataset.stepDot) {
            var index = STEPS.indexOf(target.dataset.stepDot);
            if (index <= (state.reached || 0) && state.step !== 'done') { goto(target.dataset.stepDot); }
            return;
        }
        if (target.classList.contains('sq-preset')) {
            state.home.day_share = Number(target.dataset.day);
            save();
            renderDayNight();
            $('#sq-dayshare').value = state.home.day_share;
            return;
        }

        switch (target.dataset.action) {
            case 'confirm-address': goto('roof'); break;
            case 'roof-continue': goto('home'); break;
            case 'draw-mode':
                state.roof.mode = 'manual';
                state.roof.why = 'Trace the parts of your roof where panels can go.';
                state.estimate = null;
                save(); render(); break;
            case 'auto-mode':
                // Leaving drawing drops a section that was never closed.
                drawingPath = [];
                if (drawingShape) { drawingShape.setMap(null); drawingShape = null; }
                if (firstPointMarker) { firstPointMarker.setMap(null); firstPointMarker = null; }
                state.roof.mode = 'solar_api';
                state.estimate = null;
                save(); render(); break;
            case 'draw-undo':
                if (drawingPath.length) { drawingPath.pop(); redrawInProgress(); }
                else if (drawn.length) { drawn.pop().setMap(null); syncPolygons(); }
                break;
            case 'draw-finish': finishSection(); break;
            case 'draw-clear': clearDrawing(); syncPolygons(); break;
            case 'goto': goto(target.dataset.to); break;
            case 'restart': restart(); break;
            case 'submit': submitQuote(); break;
        }
    });

    document.addEventListener('change', function (event) {
        var choice = event.target.dataset && event.target.dataset.choice;
        if (choice === 'inverter') {
            state.inverter_type_id = Number(event.target.value);
            state.module_type_id = null;
            fetchEstimate();
        } else if (choice === 'module') {
            state.module_type_id = Number(event.target.value);
            fetchEstimate();
        }
    });

    document.addEventListener('input', function (event) {
        if (event.target.id === 'sq-message') { state.message = event.target.value; save(); }
    });

    function bindHome() {
        var billBox = $('#sq-billup');
        if (billBox) {
            $('#sq-bill-file').addEventListener('change', function (event) {
                uploadBill(event.target.files[0]);
                event.target.value = '';
            });
            billBox.addEventListener('click', function (event) {
                var action = event.target.closest('[data-action]');
                if (!action) { return; }
                if (action.dataset.action === 'bill-replace') { $('#sq-bill-file').click(); }
                if (action.dataset.action === 'bill-remove') { state.home.bill = null; save(); renderHome(); }
            });
            ['dragenter', 'dragover'].forEach(function (name) {
                billBox.addEventListener(name, function (event) { event.preventDefault(); billBox.classList.add('is-drag'); });
            });
            ['dragleave', 'drop'].forEach(function (name) {
                billBox.addEventListener(name, function (event) { event.preventDefault(); billBox.classList.remove('is-drag'); });
            });
            billBox.addEventListener('drop', function (event) {
                if (!billReading && event.dataTransfer.files.length) { uploadBill(event.dataTransfer.files[0]); }
            });
        }
        $('#sq-bill').addEventListener('input', function (event) {
            state.home.monthly_bill = Number(event.target.value);
            $('#sq-bill-input').value = state.home.monthly_bill;
            renderBillHint();
            save();
        });
        $('#sq-bill-input').addEventListener('input', function (event) {
            var value = Number(event.target.value);
            if (value > 0) {
                state.home.monthly_bill = value;
                $('#sq-bill').value = Math.min(1000, value);
                renderBillHint();
                save();
            }
        });
        $('#sq-dayshare').addEventListener('input', function (event) {
            state.home.day_share = Number(event.target.value);
            renderDayNight();
            save();
        });
        $('#sq-utility').addEventListener('change', function (event) {
            state.home.utility_company_id = event.target.value;
            renderBillHint();
            save();
        });
        $('#sq-phone').addEventListener('input', function (event) {
            var d = event.target.value.replace(/\D/g, '').replace(/^1/, '').slice(0, 10);
            event.target.value = d.length > 6 ? '(' + d.slice(0, 3) + ') ' + d.slice(3, 6) + '-' + d.slice(6)
                : d.length > 3 ? '(' + d.slice(0, 3) + ') ' + d.slice(3) : d;
        });
        $('#sq-home-form').addEventListener('submit', onHomeSubmit);
        $('#sq-address-form').addEventListener('submit', onAddressSubmit);
    }

    // ---------- Google Maps ----------
    window.solarQuoteMapsReady = function () {
        mapsReady = true;
        var center = state.place ? { lat: state.place.lat, lng: state.place.lng } : { lat: 34.05, lng: -118.25 };
        map = new google.maps.Map($('#sq-map'), {
            center: center, zoom: state.place ? 20 : 9, mapTypeId: 'satellite', tilt: 0,
            streetViewControl: false, fullscreenControl: false, mapTypeControl: false, rotateControl: false,
            clickableIcons: false, gestureHandling: 'greedy'
        });
        map.addListener('click', onMapClick);
        if (state.place) { placeMarker(); }

        bindAddressSuggestions();

        render();
        if (state.step === 'roof') { enterRoof(); }
    };

    window.gm_authFailure = function () {
        showAddressError('The map could not load (Google Maps key problem). Please call us for a quote.');
    };

    bindHome();
    if (state.step === 'done') { state = fresh(); }
    render();
})();
