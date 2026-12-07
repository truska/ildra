(() => {
    const tickets = () => [...document.querySelectorAll('#pricingRowsTbody tr')].flatMap(row => {
        const name = row.querySelector('[name^="event_row_class_name["]')?.value.trim() || '';
        const code = row.querySelector('[name^="event_row_class_code["]')?.value.trim() || '';
        const enabled = row.querySelector('input[type="checkbox"][name^="event_row_enabled["]');
        return (name || code) && (!enabled || enabled.checked) ? [{key:code || name, label:name || code}] : [];
    });
    window.renderAttendeeTicketRules = (container, block, onChange) => {
        const panel = document.createElement('div');panel.className = 'w-100 border-top pt-2 mt-2';
        const label = document.createElement('label');label.className = 'd-block';
        const all = document.createElement('input');all.type = 'checkbox';all.className = 'form-check-input me-2';all.checked = block.ticket_keys == null;
        label.append(all, document.createTextNode('Show this menu for all ticket types'));panel.append(label);
        const choices = document.createElement('div');choices.className = 'd-flex flex-wrap gap-3 mt-2';choices.hidden = all.checked;choices.classList.toggle('d-none', all.checked);
        const selected = new Set(block.ticket_keys || []), current = tickets(), offered = new Set(current.map(ticket => ticket.key));
        for (const key of selected) if (!offered.has(key)) current.push({key, label:key + ' (not in current pricing — reselect)'});
        current.forEach(ticket => {
            const label = document.createElement('label'), input = document.createElement('input');input.type = 'checkbox';input.className = 'form-check-input me-1';input.value = ticket.key;input.checked = selected.has(ticket.key);
            input.addEventListener('change', () => {block.ticket_keys = [...choices.querySelectorAll('input:checked')].map(input => input.value);onChange();});
            label.append(input, document.createTextNode(ticket.label));choices.append(label);
        });
        if (!current.length) choices.textContent = 'Add and enable ticket pricing rows, then choose which tickets use this menu.';
        all.addEventListener('change', () => {
            block.ticket_keys = all.checked ? null : [...choices.querySelectorAll('input:checked')].map(input => input.value);
            choices.hidden = all.checked;choices.classList.toggle('d-none', all.checked);onChange();
        });
        panel.append(choices);container.append(panel);
    };
})();
