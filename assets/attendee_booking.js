(() => {
    const form = document.getElementById('attendee-form');if (!form) return;
    const box = document.getElementById('attendees'), template = document.getElementById('attendee-template');
    const cents = value => Math.round(Number(value || 0) * 100);
    const total = () => {
        let amount = 0;
        box.querySelectorAll('select[name$="[ticket]"]').forEach(select => amount += cents(select.selectedOptions[0]?.dataset.price));
        form.querySelectorAll('input[data-adjustment]:checked:not(:disabled)').forEach(input => amount += cents(input.dataset.adjustment));
        document.getElementById('entry-total').textContent = '£' + (amount / 100).toFixed(2);
    };
    const syncMenus = card => {
        const ticket = card.querySelector('select[name$="[ticket]"]'), key = ticket.selectedOptions[0]?.dataset.ticketKey;
        card.querySelectorAll('[data-attendee-component]').forEach(fieldset => {
            const keys = JSON.parse(fieldset.dataset.ticketKeys || 'null');
            const active = Boolean(ticket.value && (keys === null || keys.includes(key)));
            fieldset.hidden = !active;fieldset.disabled = !active;fieldset.classList.toggle('d-none', !active);
            if (!active) {
                fieldset.querySelectorAll('input').forEach(input => {input.checked = false;});
                fieldset.querySelector('[data-menu-error]').hidden = true;
            }
        });
    };
    const renumber = () => {
        [...box.children].forEach((card, index) => {
            card.querySelector('.attendee-number').textContent = index + 1;
            card.querySelectorAll('[name]').forEach(input => input.name = input.name.replace(/attendees\[(?:\d+|__INDEX__)\]/, `attendees[${index}]`));
            const dietary = card.querySelector('[data-dietary-input]');
            if (dietary) {
                dietary.id = `attendee-dietary-${index}`;
                const wrapper = dietary.closest('[data-dietary-field]');
                wrapper.querySelector('label').htmlFor = dietary.id;
                const error = wrapper.querySelector('[data-dietary-error]');
                if (error) {error.id = `${dietary.id}-error`;dietary.setAttribute('aria-describedby', error.id);}
            }
            card.querySelector('.remove-attendee').disabled = box.children.length === 1;
        });
        document.getElementById('add-attendee').disabled = box.children.length >= 100;
    };
    document.getElementById('add-attendee').addEventListener('click', () => {
        if (box.children.length >= 100) return;
        box.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(box.children.length)));
        renumber();syncMenus(box.lastElementChild);total();box.lastElementChild.querySelector('input')?.focus();
    });
    box.addEventListener('click', event => {
        const remove = event.target.closest('.remove-attendee');
        if (!remove || box.children.length <= 1) return;
        remove.closest('.attendee').remove();renumber();total();
    });
    form.addEventListener('change', event => {
        if (event.target.matches('select[name$="[ticket]"]')) syncMenus(event.target.closest('.attendee'));
        const fieldset = event.target.closest('[data-attendee-component]');
        if (fieldset?.querySelector('input:checked')) fieldset.querySelector('[data-menu-error]').hidden = true;
        total();
    });
    form.addEventListener('submit', event => {
        let first;
        form.querySelectorAll('[data-attendee-component][data-required="1"]').forEach(fieldset => {
            if (fieldset.disabled || fieldset.hidden) return;
            const valid = Boolean(fieldset.querySelector('input:checked'));
            fieldset.querySelector('[data-menu-error]').hidden = valid;
            if (!valid && !first) first = fieldset.querySelector('input');
        });
        if (first) {event.preventDefault();first.focus();}
    });
    renumber();box.querySelectorAll('.attendee').forEach(syncMenus);total();
})();
