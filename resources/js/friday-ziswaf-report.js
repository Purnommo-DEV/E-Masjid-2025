document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-copy-friday]')
    if (!button) return
    const card = button.closest('[data-friday-report]')
    const source = card.querySelector('[data-friday-text]')
    const status = card.querySelector('[data-copy-status]')
    button.disabled = true
    try {
        try {
            await navigator.clipboard.writeText(source.value)
        } catch {
            source.hidden = false
            source.style.position = 'fixed'
            source.style.opacity = '0'
            source.select()
            if (!document.execCommand('copy')) throw new Error('Clipboard unavailable')
        }
        status.textContent = 'Laporan berhasil disalin. Siap ditempel ke WhatsApp.'
    } catch {
        status.textContent = 'Gagal menyalin otomatis. Silakan salin teks laporan di bawah.'
        source.hidden = false
        source.style.position = ''
        source.style.opacity = ''
        source.className = 'mt-3 w-full rounded-xl border-slate-300 text-sm'
        source.rows = 12
        source.focus()
        source.select()
        return
    } finally {
        button.disabled = false
    }
    source.hidden = true
    button.focus()
})
