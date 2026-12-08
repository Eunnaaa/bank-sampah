<form method="POST" action="{{ route('warga.withdrawals.revoke') }}" data-confirm="Batalkan kode persetujuan ini? Pengurus tidak akan bisa memakainya.">
    @csrf
    @method('DELETE')
    <button type="submit" class="secondary-button">Batalkan Kode</button>
</form>
