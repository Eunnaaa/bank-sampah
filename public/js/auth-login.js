(() => {
    const input = document.getElementById('login-secret');
    const toggle = document.querySelector('[data-login-secret-toggle]');

    if (!(input instanceof HTMLInputElement) || !(toggle instanceof HTMLButtonElement)) {
        return;
    }

    const showIcon = toggle.querySelector('[data-secret-icon="show"]');
    const hideIcon = toggle.querySelector('[data-secret-icon="hide"]');

    const setSecretVisible = (visible) => {
        input.type = visible ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(visible));
        toggle.setAttribute(
            'aria-label',
            visible ? 'Sembunyikan PIN atau kata sandi' : 'Tampilkan PIN atau kata sandi'
        );

        if (showIcon instanceof HTMLElement) {
            showIcon.hidden = visible;
        }
        if (hideIcon instanceof HTMLElement) {
            hideIcon.hidden = !visible;
        }
    };

    toggle.addEventListener('click', () => {
        setSecretVisible(input.type === 'password');
    });

    toggle.hidden = false;
})();
