(() => {
    const endpoint = document.currentScript.dataset.endpoint;
    document.querySelectorAll('form[data-address-lookup]').forEach((form, index) => {
        const postcode = form.querySelector('[name="contact_postcode"], [name="postcode"]');
        const address = form.querySelector('[name="contact_address"], [name="address"]');
        if (!postcode || !address) return;
        const key = value => value.replace(/\s+/g, '').toUpperCase();
        const change = document.createElement('button');change.type = 'button';change.className = 'btn btn-outline-success btn-sm mb-2';change.textContent = 'Change address';
        const panel = document.createElement('div');panel.className = 'mb-3';panel.id = `address-search-panel-${index}`;
        change.setAttribute('aria-controls', panel.id);
        const label = document.createElement('label');label.className = 'form-label';label.htmlFor = `address-search-${index}`;label.textContent = 'Find address';
        const search = document.createElement('input');search.type = 'search';search.className = 'form-control';search.id = label.htmlFor;search.placeholder = 'Start typing an address or postcode';search.autocomplete = 'off';search.maxLength = 200;
        const country = document.createElement('select');country.className = 'form-select form-select-sm mt-2';country.setAttribute('aria-label', 'Address search country');country.add(new Option('United Kingdom', 'GBR'));country.add(new Option('Republic of Ireland', 'IRL'));
        const status = document.createElement('div');status.className = 'small mt-1';status.setAttribute('role', 'status');
        const results = document.createElement('div');results.className = 'list-group mt-2';results.hidden = true;results.setAttribute('role', 'group');results.setAttribute('aria-label', 'Address suggestions');results.style.maxHeight = '16rem';results.style.overflowY = 'auto';
        panel.append(label, search, country, status, results);
        const changeRow = document.createElement('div');changeRow.append(change);
        postcode.parentElement.prepend(changeRow, panel);
        const suggestionCache = new Map(), resolvedCache = new Map(), resolving = new Map();
        let timer, generation = 0, addressPostcode = key(postcode.value);
        const reset = () => {clearTimeout(timer);generation++;results.hidden = true;results.replaceChildren();status.textContent = '';};
        const setMode = () => {
            const complete = Boolean(postcode.value.trim() && address.value.trim());
            panel.hidden = complete;change.hidden = !complete;change.setAttribute('aria-expanded', String(!panel.hidden));
            country.value = /^[A-Z][0-9]{2}[A-Z0-9]{4}$/.test(key(postcode.value)) ? 'IRL' : 'GBR';
            search.value = '';
        };
        const request = async values => {
            const body = new URLSearchParams({...values, csrf:form.querySelector('[name="csrf"]')?.value || ''});
            const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', body, headers:{Accept:'application/json'}});
            if (!response.ok) throw new Error('lookup');
            return response.json();
        };
        const choose = async hit => {
            const thisRequest = ++generation;clearTimeout(timer);
            results.querySelectorAll('button').forEach(button => button.disabled = true);
            status.textContent = 'Filling in your address…';
            try {
                let data = resolvedCache.get(hit.id);
                if (!data) {
                    // Share an in-flight resolution: repeated clicks must not spend another credit.
                    if (!resolving.has(hit.id)) resolving.set(hit.id, request({action:'resolve', id:hit.id}));
                    data = await resolving.get(hit.id);
                    if (data.status === 'ready') resolvedCache.set(hit.id, data);
                }
                if (thisRequest !== generation) return;
                if (data.status !== 'ready') {status.textContent = data.message || 'Please enter the address manually.';return;}
                postcode.value = data.postcode;addressPostcode = key(postcode.value);
                address.value = data.address;
                [postcode, address].forEach(field => field.dispatchEvent(new Event('input', {bubbles:true})));
                reset();setMode();address.focus({preventScroll:true});
            } catch (_) {
                if (thisRequest === generation) status.textContent = 'Address search is unavailable. Please enter the address manually.';
            } finally {
                resolving.delete(hit.id);results.querySelectorAll('button').forEach(button => button.disabled = false);
            }
        };
        const find = async () => {
            const query = search.value.trim();
            if (query.length < 3 || panel.hidden) return;
            const thisRequest = ++generation, cacheKey = country.value + ':' + query.toLowerCase();
            status.textContent = 'Finding addresses…';results.hidden = true;
            try {
                let data = suggestionCache.get(cacheKey);
                if (!data) {
                    data = await request({action:'find', query, country:country.value});
                    if (data.status === 'ready') suggestionCache.set(cacheKey, data);
                }
                if (thisRequest !== generation) return;
                if (data.status !== 'ready') {status.textContent = data.message || 'Please enter the address manually.';return;}
                results.replaceChildren();
                data.hits.forEach(hit => {
                    const button = document.createElement('button');button.type = 'button';button.className = 'list-group-item list-group-item-action text-start';button.textContent = hit.suggestion;
                    button.addEventListener('click', () => choose(hit));results.append(button);
                });
                results.hidden = data.hits.length === 0;
                status.textContent = data.hits.length ? 'Select an address below or enter it manually.' : 'No addresses found. Try more detail or enter the address manually.';
            } catch (_) {
                if (thisRequest === generation) status.textContent = 'Address search is unavailable. Please enter the address manually.';
            }
        };
        search.addEventListener('input', () => {reset();if (search.value.trim().length >= 3) timer = setTimeout(find, 350);});
        country.addEventListener('change', () => {reset();if (search.value.trim().length >= 3) timer = setTimeout(find, 350);});
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') {event.preventDefault();clearTimeout(timer);find();}
            if (event.key === 'ArrowDown') {event.preventDefault();results.querySelector('button')?.focus();}
            if (event.key === 'Escape') reset();
        });
        results.addEventListener('keydown', event => {
            if (['ArrowDown','ArrowUp'].includes(event.key)) {
                event.preventDefault();const buttons = [...results.querySelectorAll('button')];const current = buttons.indexOf(document.activeElement);
                buttons[(current + (event.key === 'ArrowDown' ? 1 : buttons.length - 1)) % buttons.length]?.focus();
            }
            if (event.key === 'Escape') {reset();search.focus();}
        });
        change.addEventListener('click', () => {reset();panel.hidden = false;change.setAttribute('aria-expanded','true');search.focus();});
        postcode.addEventListener('input', () => {
            if (key(postcode.value) !== addressPostcode) address.value = '';
            addressPostcode = key(postcode.value);reset();
        });
        address.addEventListener('input', reset);
        form.addEventListener('address-person-changed', () => {addressPostcode = key(postcode.value);reset();setMode();});
        setMode();
    });
})();
