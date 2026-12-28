// Applied to both the settings page and the form loaded in the gallery tray.
(function () {
    'use strict';

    function rgb(hex) {
        return hex.match(/[0-9a-f]{2}/gi).map(function (v) { return parseInt(v, 16); });
    }

    function hex(channels) {
        return '#' + channels.map(function (v) { return Math.round(v).toString(16).padStart(2, '0'); }).join('');
    }

    function ink(color) {
        const c = rgb(color).map(function (v) {
            v /= 255;
            return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] > 0.179 ? '#000' : '#fff';
    }

    function bind(root) {
        const section = root.querySelector('[data-appearance]');
        if (!section || section.dataset.bound) { return; }
        section.dataset.bound = '1';
        const find = (selector) => section.querySelector(selector);
        const all = (selector) => Array.from(section.querySelectorAll(selector));
        const inputs = all('[data-hex]');
        const swatches = all('[data-color]');
        const palettes = all('[data-palette]');
        const preview = find('.theme-preview');
        const picker = find('#color-picker');
        const plane = find('[data-plane]');
        const hue = find('[data-hue]');
        const channels = all('[data-rgb]');
        let active = -1;
        let h = 0, s = 0, v = 0;
        const defaults = palettes[0].dataset.palette.split(' ');
        const colors = inputs.map((input, i) => /^#?[a-f0-9]{6}$/i.test(input.value)
            ? hex(rgb(input.value)) : defaults[i]);

        function paint() {
            const [background, panel, accent] = colors;
            preview.style.setProperty('--sample-bg', background);
            preview.style.setProperty('--sample-panel', panel);
            preview.style.setProperty('--sample-accent', accent);
            preview.style.setProperty('--sample-ink', ink(panel));
            preview.style.setProperty('--sample-button', ink(accent));
            swatches.forEach((button, i) => { button.style.backgroundColor = colors[i]; });
            palettes.forEach((button) => button.setAttribute('aria-pressed', button.dataset.palette === colors.join(' ')));
        }

        function draw() {
            find('[data-picker-code]').textContent = colors[active].toUpperCase();
            hue.value = Math.round(h);
            plane.style.backgroundColor = 'hsl(' + h + ', 100%, 50%)';
            plane.firstElementChild.style.left = (s * 100) + '%';
            plane.firstElementChild.style.top = (100 - v * 100) + '%';
            plane.firstElementChild.style.backgroundColor = colors[active];
            const values = rgb(colors[active]);
            channels.forEach((input, i) => { input.value = values[i]; });
        }

        // Preserve hue for greys, so increasing saturation restores the selected hue.
        function fromRGB() {
            const [r, g, b] = rgb(colors[active]).map((n) => n / 255);
            v = Math.max(r, g, b);
            const delta = v - Math.min(r, g, b);
            s = v ? delta / v : 0;
            if (delta) {
                const sector = v === r ? (g - b) / delta : v === g ? 2 + (b - r) / delta : 4 + (r - g) / delta;
                h = (sector * 60 + 360) % 360;
            }
            draw();
        }

        function fromHSV() {
            const values = [5, 3, 1].map(function (offset) {
                const k = (offset + h / 60) % 6;
                return 255 * v * (1 - s * Math.max(0, Math.min(k, 4 - k, 1)));
            });
            inputs[active].value = colors[active] = hex(values);
            draw();
            paint();
        }

        function select(index) {
            active = index;
            picker.hidden = index === -1;
            swatches.forEach((button, i) => button.setAttribute('aria-expanded', index === i));
            if (picker.hidden) { return; }
            find('[data-color-label]').textContent = inputs[index].labels[0].textContent;
            fromRGB();
            if (picker.scrollIntoView) { picker.scrollIntoView({block: 'nearest'}); }
        }

        inputs.forEach(function (input, i) {
            swatches[i].addEventListener('click', () => select(active === i ? -1 : i));
            input.addEventListener('input', function () {
                if (!/^#?[0-9a-f]{6}$/i.test(input.value)) { return; }
                colors[i] = hex(rgb(input.value));
                if (active === i) { fromRGB(); }
                paint();
            });
        });
        palettes.forEach(function (button) {
            button.addEventListener('click', function () {
                button.dataset.palette.split(' ').forEach((value, i) => { inputs[i].value = colors[i] = value; });
                if (active !== -1) { fromRGB(); }
                paint();
            });
        });
        find('[data-picker-close]').addEventListener('click', function () {
            swatches[active].focus();
            select(-1);
        });
        hue.addEventListener('input', function () {
            h = Number(hue.value);
            fromHSV();
        });
        channels.forEach(function (input) {
            input.addEventListener('input', function () {
                if (channels.some((c) => !c.value || !c.validity.valid)) { return; }
                inputs[active].value = colors[active] = hex(channels.map((c) => Number(c.value)));
                fromRGB();
                paint();
            });
            input.addEventListener('change', draw);
        });

        const clamp = (n) => Math.min(1, Math.max(0, n));
        function move(event) {
            const rect = plane.getBoundingClientRect();
            s = clamp((event.clientX - rect.left) / rect.width);
            v = 1 - clamp((event.clientY - rect.top) / rect.height);
            fromHSV();
        }
        plane.addEventListener('pointerdown', function (event) {
            if (event.button !== 0 || !event.isPrimary) { return; }
            plane.setPointerCapture(event.pointerId);
            move(event);
        });
        plane.addEventListener('pointermove', (event) => {
            if (plane.hasPointerCapture(event.pointerId)) { move(event); }
        });
        plane.addEventListener('keydown', function (event) {
            const step = event.shiftKey ? 0.1 : 0.01;
            switch (event.key) {
                case 'ArrowLeft': s = clamp(s - step); break;
                case 'ArrowRight': s = clamp(s + step); break;
                case 'ArrowDown': v = clamp(v - step); break;
                case 'ArrowUp': v = clamp(v + step); break;
                default: return;
            }
            event.preventDefault();
            fromHSV();
        });

        const title = section.closest('form').querySelector('[name="site_title"]');
        title.addEventListener('input', () => { preview.querySelector('strong').textContent = title.value; });
        const upload = find('#theme_logo');
        const reset = find('[name="remove_logo"]');
        const icon = find('[data-logo-preview]');
        const original = icon.getAttribute('src');
        function showLogo(src) {
            if (src) { icon.src = src; } else { icon.removeAttribute('src'); }
            icon.hidden = !src;
            find('[data-logo-mark]').hidden = !!src;
            find('[data-logo-reset]').hidden = !original && !upload.files.length;
        }
        function previewLogo() {
            const file = upload.files[0];
            find('[data-filename-preview]').textContent = file ? file.name : '';
            if (reset.checked || !file || file.size > 2097152 || !/^image\/(png|jpeg|webp)$/.test(file.type)) {
                showLogo(reset.checked ? null : original);
                return;
            }
            const reader = new FileReader();
            reader.onload = () => {
                if (upload.files[0] === file && !reset.checked) { showLogo(reader.result); }
            };
            reader.readAsDataURL(file);
        }
        upload.addEventListener('change', () => { reset.checked = false; previewLogo(); });
        reset.addEventListener('change', () => {
            if (reset.checked) { upload.value = ''; }
            previewLogo();
        });
        paint();
    }
    window.bindAppearance = bind;
    bind(document);
})();
