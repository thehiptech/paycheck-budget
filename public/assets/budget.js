/* Popups, and dragging amounts on the sheet. Without this script the same links load the
   page with the popup already open, and a bill is moved from that popup. */
(() => {
    'use strict';
    document.querySelectorAll('[data-open]').forEach((link) => {
        const dialog = document.getElementById(link.dataset.open);
        if (!dialog || typeof dialog.showModal !== 'function') return;
        link.addEventListener('click', (event) => {
            event.preventDefault();
            if (!dialog.open) dialog.showModal();
        });
    });
    document.querySelectorAll('dialog').forEach((dialog) => {
        if (typeof dialog.showModal !== 'function') return;
        const close = dialog.querySelector('[data-close]');
        // A popup the server opened: make it a real modal, and leave its address when closed.
        const fromServer = dialog.hasAttribute('data-server');
        if (fromServer) {
            dialog.removeAttribute('open');
            dialog.showModal();
        }
        close.addEventListener('click', (event) => {
            if (fromServer) return;
            event.preventDefault();
            dialog.close();
        });
        dialog.addEventListener('cancel', (event) => {
            if (!fromServer) return;
            event.preventDefault();
            location.replace(close.href);
        });
    });
})();

/* The sheet: drag an amount along its row to another paycheck. Touch holds it first, so a swipe
   still scrolls. */
(() => {
    'use strict';
    const sheet = document.querySelector('.sheet');
    const form = document.getElementById('move-form');
    if (!sheet || !form) return;
    let drag = null;
    let dragged = false;

    // Marking and moving reload the page: come back to the same spot.
    const keepPlace = () => {
        try { sessionStorage.setItem('budget-place', JSON.stringify([sheet.scrollLeft, sheet.scrollTop])); } catch (e) { /* private mode */ }
    };
    try {
        const place = JSON.parse(sessionStorage.getItem('budget-place'));
        sessionStorage.removeItem('budget-place');
        const now = sheet.querySelector('th[data-now]');
        if (place) {
            sheet.scrollLeft = place[0];
            sheet.scrollTop = place[1];
        } else if (now) {   // open on the current paycheck; past ones are a swipe to the right
            sheet.scrollLeft += now.getBoundingClientRect().left - sheet.getBoundingClientRect().left
                - sheet.querySelector('thead th').offsetWidth;
        }
    } catch (e) { /* nothing saved */ }
    sheet.addEventListener('submit', keepPlace);
    // A paycheck amount saves as soon as you leave its box. The usual figure or blank undoes a change.
    sheet.addEventListener('change', (event) => {
        if (event.target.classList.contains('payin')) event.target.form.requestSubmit();
    });
    sheet.addEventListener('focusin', (event) => {
        if (event.target.classList.contains('payin')) event.target.select();
    });

    const cellUnder = (event) => {
        const at = document.elementFromPoint(event.clientX, event.clientY);
        const cell = at && at.closest('td[data-p]');
        return cell && cell.parentElement === drag.chip.closest('tr') ? cell : null;
    };
    const follow = (event) => {
        drag.ghost.style.left = (event.clientX - 60) + 'px';
        drag.ghost.style.top = (event.clientY - 52) + 'px';
        const box = sheet.getBoundingClientRect();
        if (event.clientX > box.right - 36) sheet.scrollLeft += 14;
        const names = sheet.querySelector('tbody th');
        if (event.clientX < box.left + (names ? names.offsetWidth : 0) + 20) sheet.scrollLeft -= 14;
        sheet.querySelectorAll('.over').forEach((cell) => cell.classList.remove('over'));
        const cell = cellUnder(event);
        if (cell) cell.classList.add('over');
    };
    const lift = (event) => {
        drag.on = true;
        dragged = true;
        drag.ghost = document.createElement('div');
        drag.ghost.className = 'ghost';
        drag.ghost.textContent = drag.chip.dataset.name;
        document.body.appendChild(drag.ghost);
        drag.chip.classList.add('lifted');
        follow(event);
    };
    const end = () => {
        if (!drag) return;
        clearTimeout(drag.timer);
        if (drag.ghost) drag.ghost.remove();
        drag.chip.classList.remove('lifted');
        sheet.querySelectorAll('.over').forEach((cell) => cell.classList.remove('over'));
        drag = null;
    };

    sheet.addEventListener('pointerdown', (event) => {
        const chip = event.target.closest('.chip');
        dragged = false;
        if (!chip || event.button !== 0) return;
        drag = { chip, x: event.clientX, y: event.clientY, on: false };
        if (event.pointerType === 'touch') drag.timer = setTimeout(() => { if (drag) lift(event); }, 250);
    });
    document.addEventListener('pointermove', (event) => {
        if (!drag) return;
        if (drag.on) { follow(event); return; }
        if (Math.abs(event.clientX - drag.x) + Math.abs(event.clientY - drag.y) <= 8) return;
        if (event.pointerType === 'touch') end(); else lift(event);
    });
    document.addEventListener('pointerup', (event) => {
        if (drag && drag.on) {
            const cell = cellUnder(event);
            if (cell && cell !== drag.chip.closest('td')) {
                form.elements.key.value = drag.chip.dataset.key;
                form.elements.to.value = cell.dataset.p;
                keepPlace();
                form.submit();
            }
        }
        end();
    });
    document.addEventListener('pointercancel', end);
    sheet.addEventListener('touchmove', (event) => { if (drag && drag.on) event.preventDefault(); }, { passive: false });
    sheet.addEventListener('contextmenu', (event) => { if (event.target.closest('.chip')) event.preventDefault(); });
    // The click that ends a drag must not also open the popup.
    sheet.addEventListener('click', (event) => {
        if (!dragged) return;
        dragged = false;
        event.preventDefault();
    }, true);
})();

/* The light/dark switch. The choice is kept in a cookie so the server can draw the page in it. */
(() => {
    'use strict';
    const button = document.querySelector('[data-theme-toggle]');
    if (!button) return;
    button.hidden = false;
    button.addEventListener('click', () => {
        const root = document.documentElement;
        const now = root.dataset.theme || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        const next = now === 'dark' ? 'light' : 'dark';
        root.dataset.theme = next;
        document.cookie = 'budget_theme=' + next + '; path=' + new URL('./', location.href).pathname + '; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
        document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => { meta.content = next === 'dark' ? '#2a3650' : '#33425c'; });
    });
})();

/* The bill popup: the big amount fits what is typed, and Reset puts the usual figure back. */
(() => {
    'use strict';
    document.querySelectorAll('input[data-usual]').forEach((input) => {
        const form = input.form;
        const differs = form.querySelector('[data-differs]');
        const fit = () => {
            input.style.width = (Math.max(2, (input.value || input.placeholder).length) + 0.5) + 'ch';
            differs.hidden = input.value === '' || input.value === input.dataset.usual;
        };
        input.addEventListener('input', fit);
        input.addEventListener('focus', () => input.select());
        form.querySelector('[data-reset]').addEventListener('click', () => { input.value = input.dataset.usual; fit(); });
        fit();
    });
})();

/* The top menu closes once something is chosen, or on a tap elsewhere. */
(() => {
    'use strict';
    const menu = document.querySelector('details.menu');
    if (!menu) return;
    document.addEventListener('click', (event) => {
        if (menu.open && (!menu.contains(event.target) || event.target.closest('.list > *'))) menu.open = false;
    });
})();

/* A long paycheck amount widens its column instead of being cut off. */
document.querySelectorAll('.payin').forEach((input) => { input.style.minWidth = input.value.length + 'ch'; });

/* Lets the installed app show its own screen when there is no connection. See sw.js. */
if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
