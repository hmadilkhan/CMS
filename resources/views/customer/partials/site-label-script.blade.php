{{-- Live duplicate check + Site Label autofill. Pairs with customer.partials.site-label. --}}
<style>
    .site-label-hint { font-size: 12px; color: #8A5A3C; margin-top: 6px; }
    .site-label-hint.is-error { color: #B42318; font-weight: 600; }
    .same-name-box { border: 1px solid #F3C9A6; background: #FFF6EE; border-radius: 14px; padding: 14px 16px; color: #5A260B; }
    .same-name-title { font-weight: 700; font-size: 15px; }
    .same-name-sub { font-size: 13px; margin-top: 2px; }
    .same-name-item { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; background: #fff; border: 1px solid #F6DCC6; border-radius: 10px; padding: 9px 12px; margin-top: 8px; font-size: 13px; color: #3B1A08; }
    .same-name-item a { color: #C2601F; font-weight: 600; text-decoration: none; }
    .same-name-pill { display: inline-block; font-size: 11px; font-weight: 700; background: #FDE7D3; color: #7A3410; border-radius: 999px; padding: 2px 8px; margin-left: 4px; }
    .same-name-foot { font-size: 13px; margin-top: 10px; }
    .same-name-foot:empty { display: none; }
</style>
<script>
    (function() {
        var box = document.getElementById('same-name-check');
        var label = document.getElementById('site_label');
        var hint = document.getElementById('site-label-hint');
        if (!box || !label) return;

        var HINT_OPTIONAL = 'Only needed when another project has the same name.';
        // A label already on file (or typed back after a failed save) is the user's own.
        var touched = label.value.trim() !== '';
        var timer = null, seq = 0;

        function val(id) {
            var el = document.getElementById(id);
            return el ? el.value.trim() : '';
        }

        function el(tag, cls, text) {
            var node = document.createElement(tag);
            if (cls) node.className = cls;
            if (text !== undefined) node.textContent = text;
            return node;
        }

        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(run, 400);
        }

        function run() {
            var mine = ++seq;
            var params = new URLSearchParams({
                first_name: val('first_name'),
                last_name: val('last_name'),
                email: val('email'),
                phone: val('phone'),
                street: val('street'),
                site_label: label.value.trim(),
                label_touched: touched ? 1 : 0,
                customer_id: box.dataset.customerId || ''
            });
            fetch(box.dataset.url + '?' + params.toString(), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin'
                })
                .then(function(r) { return r.ok ? r.json() : null; })
                .then(function(d) { if (d && mine === seq) render(d); })
                .catch(function() {});
        }

        function render(d) {
            if (!touched) label.value = d.label_required ? (d.suggested_label || '') : '';

            hint.classList.toggle('is-error', !!d.label_error);
            hint.textContent = d.label_error ? d.label_error :
                d.label_required ? 'Required: another project has this name. Filled from the street - change it if you like.' :
                (d.editing && d.same_name_count ? 'Optional: other projects have this name. This one keeps its name unless you type a label.' : HINT_OPTIONAL);

            if (!d.matches.length && !d.hidden) {
                box.hidden = true;
                return;
            }

            var name = (val('first_name') + ' ' + val('last_name')).trim();
            box.querySelector('.same-name-title').textContent = d.same_name_count ?
                (d.same_name_count === 1 ? '1 project already uses the name ' : d.same_name_count + ' projects already use the name ') + name :
                'Same email or phone as another customer';
            box.querySelector('.same-name-sub').textContent = d.same_name_count ? (d.editing ?
                    'This project keeps its name. Add a Site Label only if you want to tell them apart now.' :
                    'This project gets a Site Label so they can be told apart. If it is the same customer, check it is not being entered twice.') :
                'Is this the same person, with the name spelled differently? Check before creating a second customer.';

            var list = box.querySelector('.same-name-list');
            list.replaceChildren();
            d.matches.forEach(function(m) {
                var row = el('div', 'same-name-item');
                var left = el('span');
                var open = el('a', '', '#' + m.code + ' ' + m.name);
                open.href = m.url;
                open.target = '_blank';
                open.rel = 'noopener';
                left.appendChild(open);
                if (m.address) left.appendChild(document.createTextNode(' · ' + m.address));
                var right = el('span', '', [m.lane, m.status].filter(Boolean).join(' · '));
                m.reasons.forEach(function(r) { right.appendChild(el('span', 'same-name-pill', r)); });
                row.appendChild(left);
                row.appendChild(right);
                list.appendChild(row);
            });
            if (d.hidden) {
                list.appendChild(el('div', 'same-name-item', d.hidden === 1 ?
                    '1 more project you cannot open.' : d.hidden + ' more projects you cannot open.'));
            }

            var foot = box.querySelector('.same-name-foot');
            foot.replaceChildren();
            if (d.saved_as && d.same_name_count && !d.editing) {
                foot.appendChild(document.createTextNode('Will be saved as '));
                foot.appendChild(el('b', '', d.saved_as));
            }
            box.hidden = false;
        }

        label.addEventListener('input', function() {
            touched = label.value.trim() !== '';
            schedule();
        });
        ['first_name', 'last_name', 'email', 'phone', 'street'].forEach(function(id) {
            var input = document.getElementById(id);
            if (input) input.addEventListener('input', schedule);
        });

        if (val('first_name') && val('last_name')) run();
    })();
</script>
