<script defer src="{{ \App\Support\VersionedAsset::url('js/alpine-csp-3.17.5.min.js') }}" integrity="sha384-Q4UOujiwqAb/jTt3ki4pdkETk4I3rIFQX8h271PLI41okj/YIKY7IQQFMw73wkrX" nonce="{{ $cspNonce ?? '' }}"></script>
<script nonce="{{ $cspNonce ?? '' }}">
    // Alpine versi CSP tidak menjalankan fungsi global, template literal, atau optional chaining di atribut HTML.
    // Logika halaman ditaruh di komponen Alpine.data(), dan bagian yang dipakai bersama ada di sini.
    window.SiBank = {
        UUID_PLACEHOLDER: '00000000-0000-0000-0000-000000000000',

        // Gabungkan bagian komponen tanpa menghilangkan getter, yang hilang jika memakai spread atau Object.assign.
        merge(...parts) {
            const target = {};
            parts.forEach((part) => Object.defineProperties(target, Object.getOwnPropertyDescriptors(part)));

            return target;
        },

        rupiah(amount) {
            return 'Rp ' + Math.abs(Number(amount) || 0).toLocaleString('id-ID');
        },

        // Modal struk transaksi yang dipakai di dashboard, laporan, dan buku mutasi.
        receiptViewer(urlTemplate) {
            return {
                showReceiptModal: false,
                isLoadingReceipt: false,
                receiptData: null,

                async viewReceipt(txId) {
                    this.isLoadingReceipt = true;
                    this.showReceiptModal = true;
                    try {
                        const response = await fetch(urlTemplate.replace(window.SiBank.UUID_PLACEHOLDER, txId), { headers: { Accept: 'application/json' } });
                        if (! response.ok) throw new Error('Struk tidak dapat dimuat.');
                        this.receiptData = (await response.json()).data;
                    } catch (error) {
                        this.showReceiptModal = false;
                        alert(error.message);
                    } finally {
                        this.isLoadingReceipt = false;
                    }
                },

                openReceipt(txId) {
                    return this.viewReceipt(txId);
                },

                closeReceipt() {
                    this.showReceiptModal = false;
                },

                rupiah(amount) {
                    return window.SiBank.rupiah(amount);
                },

                get receipt() {
                    return this.receiptData || {};
                },

                get hasReceipt() {
                    return ! this.isLoadingReceipt && this.receiptData !== null;
                },

                get isDeposit() {
                    return this.receipt.type === 'deposit';
                },

                get isReversal() {
                    return Boolean(this.receipt.reversalOfId);
                },

                get receiptTitle() {
                    if (this.isReversal) return this.isDeposit ? 'BUKTI KOREKSI SETORAN' : 'BUKTI KOREKSI PENCAIRAN';

                    return this.isDeposit ? 'BUKTI PENIMBANGAN & SETORAN' : this.receipt.channelLabel;
                },

                get reversalOriginLabel() {
                    return this.isDeposit ? 'Setoran asal' : 'Pencairan asal';
                },

                get officerName() {
                    return this.receipt.officerName || 'Petugas RT';
                },

                get receiptItems() {
                    return this.receipt.items || [];
                },

                get hasItems() {
                    return this.receiptItems.length > 0;
                },

                itemLabel(item) {
                    return (item.name || 'Komoditas') + ': ' + item.weight + ' ' + (item.unit || 'kg') + ' × ' + this.rupiah(item.price);
                },

                itemShortLabel(item) {
                    return (item.name || 'Komoditas') + ' (' + item.weight + ' ' + (item.unit || 'kg') + ')';
                },

                itemSubtotal(item) {
                    return this.rupiah(item.subtotal);
                },

                get newBalanceText() {
                    return this.receipt.newBalance == null ? 'Tidak tersedia untuk transaksi lama' : this.rupiah(this.receipt.newBalance);
                },

                get totalLabel() {
                    if (this.isReversal) return this.isDeposit ? 'Pengurangan Saldo:' : 'Pengembalian Saldo:';

                    return this.isDeposit ? 'Total Setoran Masuk:' : 'Total Pencairan:';
                },

                get totalText() {
                    return this.rupiah(this.receipt.totalAmount);
                },

                get waUrl() {
                    return this.receipt.whatsappUrl || '#';
                },
            };
        },
    };

    // Konfirmasi lewat atribut data-confirm, pengganti onsubmit/onclick inline yang diblokir CSP.
    document.addEventListener('submit', (event) => {
        const message = event.target.dataset ? event.target.dataset.confirm : null;
        if (message && ! window.confirm(message)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest ? event.target.closest('[data-confirm-click]') : null;
        if (trigger && ! window.confirm(trigger.dataset.confirmClick)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    // Tombol cetak dan pilihan yang langsung mengirim form, pengganti onclick/onchange inline.
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest ? event.target.closest('[data-print]') : null;
        if (trigger) {
            event.preventDefault();
            window.print();
        }
    });

    document.addEventListener('change', (event) => {
        if (event.target.matches && event.target.matches('[data-auto-submit]') && event.target.form) {
            event.target.form.requestSubmit();
        }
    });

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
