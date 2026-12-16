@once
@push('scripts')
<script>
window.SantunanAge = {
    evaluate(value, bounds) {
        const parse = text => {
            if (!/^\d{4}-\d{2}-\d{2}$/.test(text || '')) return null;
            const [y, m, d] = text.split('-').map(Number);
            const date = new Date(Date.UTC(y, m - 1, d));
            return date.getUTCFullYear() === y && date.getUTCMonth() === m - 1 && date.getUTCDate() === d ? date : null;
        };
        const birth = parse(value), reference = parse(bounds?.reference_date);
        if (!birth || !reference || birth > reference) return {valid: false, input_valid: false, error: 'Tanggal lahir harus valid dan tidak melewati tanggal acuan program.'};
        const y = birth.getUTCFullYear(), m = birth.getUTCMonth(), d = birth.getUTCDate();
        let years = reference.getUTCFullYear() - y;
        if (new Date(Date.UTC(y + years, m, d)) > reference) years--;
        let months = (reference.getUTCFullYear() - y - years) * 12 + reference.getUTCMonth() - m;
        while (new Date(Date.UTC(y + years, m + months, d)) > reference) months--;
        const days = Math.round((reference - new Date(Date.UTC(y + years, m + months, d))) / 86400000);
        const valid = value >= bounds.earliest_birth_date;
        return {valid, input_valid: true, years, months, days, error: valid ? '' : `Usia melebihi batas kelayakan santunan ${bounds.limit_label} pada acuan ${bounds.reference_date}. Pendaftaran dan verifikasi data tetap diperbolehkan; tidak memenuhi kelayakan kupon.`};
    }
};
</script>
@endpush
@endonce
