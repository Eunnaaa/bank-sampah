<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.17.5/dist/cdn.min.js" integrity="sha384-FYLKjwG3aohNhNZoVG8sY/5ntunm+MqylL90Q+rT3OM7AwV9/BKFjk/RjoIpIgsI" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
    document.addEventListener('alpine:init', () => {
        Alpine.directive('dialog', (el, { expression }, { evaluate, evaluateLater, effect }) => {
            const isOpen = evaluateLater(expression);
            let shouldBeOpen = false;

            effect(() => isOpen((open) => {
                shouldBeOpen = open;
                if (! open && el.open) {
                    el.close();
                } else if (open) {
                    // Sama seperti x-show: tunda agar @click.away pada isi dialog tidak menangkap klik pembukanya.
                    setTimeout(() => shouldBeOpen && ! el.open && el.showModal());
                }
            }));
            el.addEventListener('close', () => evaluate(`${expression} = false`));
        });
    });
</script>
