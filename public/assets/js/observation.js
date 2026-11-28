(() => {
    const form = document.getElementById('observation-form');
    const progress = document.querySelector('.observation-score-progress .progress');
    const progressBar = document.getElementById('score-progress-bar');
    const progressStatus = document.getElementById('score-progress-status');
    const draftStatus = document.getElementById('draft-status');

    if (!form) {
        return;
    }

    const updateProgress = () => {
        if (!progress || !progressBar || !progressStatus) {
            return;
        }

        const total = form.querySelectorAll('.score-selector').length;
        if (total === 0) {
            return;
        }
        const completed = form.querySelectorAll('.score-option-input:checked').length;
        const percentage = Math.round((completed / total) * 100);

        progressStatus.textContent = `${completed} dari ${total} indikator diberi skor`;
        progress.setAttribute('aria-valuenow', String(completed));
        progressBar.style.width = `${percentage}%`;
    };

    const draftKey = form.dataset.draftKey
        ? `${form.dataset.draftKey}:${window.location.pathname}`
        : '';
    const excludedNames = new Set(['csrf_token', 'schedule_id', 'stage']);
    let storage = null;
    let saveTimer = null;

    const setDraftStatus = (message) => {
        if (draftStatus) {
            draftStatus.textContent = message;
        }
    };

    const isDraftField = (field) => field.name
        && !excludedNames.has(field.name)
        && !['hidden', 'submit', 'button'].includes(field.type);

    const restoreDraft = (values) => {
        for (const field of form.elements) {
            if (!isDraftField(field) || !Object.prototype.hasOwnProperty.call(values, field.name)) {
                continue;
            }

            if (field.type === 'radio') {
                field.checked = values[field.name] === field.value;
            } else if (typeof values[field.name] === 'string') {
                field.value = values[field.name];
            }
        }
    };

    const collectDraft = () => {
        const values = {};
        for (const field of form.elements) {
            if (!isDraftField(field)) {
                continue;
            }

            if (field.type === 'radio') {
                if (field.checked) {
                    values[field.name] = field.value;
                }
            } else {
                values[field.name] = field.value;
            }
        }
        return values;
    };

    const saveDraft = () => {
        if (!storage || !draftKey) {
            setDraftStatus('Penyimpanan draft browser tidak tersedia; simpan tahap ke server secara manual.');
            return;
        }

        try {
            const values = collectDraft();
            storage.setItem(draftKey, JSON.stringify({
                savedAt: Date.now(),
                values,
            }));
            const savedTime = new Intl.DateTimeFormat('id-ID', {
                hour: '2-digit',
                minute: '2-digit',
            }).format(new Date());
            setDraftStatus(`Draft tersimpan sementara di tab ini pukul ${savedTime}; belum dikirim ke server.`);
        } catch (error) {
            setDraftStatus('Draft tidak dapat disimpan di browser ini; klik tombol simpan agar data dikirim ke server.');
        }
    };

    if (draftKey) {
        try {
            storage = window.sessionStorage;
        } catch (error) {
            setDraftStatus('Penyimpanan draft browser tidak tersedia; simpan tahap ke server secara manual.');
        }

        if (storage && form.dataset.draftClear === 'true') {
            try {
                storage.removeItem(draftKey);
                setDraftStatus('Tahap berhasil disimpan ke server.');
            } catch (error) {
                setDraftStatus('Tahap tersimpan ke server, tetapi draft lokal tidak dapat dihapus dari browser ini.');
            }
        } else if (storage && form.dataset.draftServerPriority !== 'true') {
            try {
                const savedDraft = storage.getItem(draftKey);
                if (savedDraft !== null) {
                    const parsedDraft = JSON.parse(savedDraft);
                    if (
                        !parsedDraft
                        || typeof parsedDraft !== 'object'
                        || !parsedDraft.values
                        || typeof parsedDraft.values !== 'object'
                        || Array.isArray(parsedDraft.values)
                    ) {
                        throw new TypeError('Format draft tidak valid.');
                    }
                    restoreDraft(parsedDraft.values);
                    setDraftStatus('Draft dari tab ini dipulihkan. Klik tombol simpan untuk mengirim perubahan ke server.');
                } else {
                    setDraftStatus('Perubahan akan disimpan sementara di tab ini; klik tombol simpan untuk mengirimnya ke server.');
                }
            } catch (error) {
                try {
                    storage.removeItem(draftKey);
                    setDraftStatus('Draft lama tidak dapat dipulihkan; data pada formulir tetap dapat disimpan ke server.');
                } catch (removeError) {
                    setDraftStatus('Draft lama tidak dapat dipulihkan maupun dihapus. Data pada formulir tetap dapat disimpan ke server.');
                }
            }
        } else if (storage && form.dataset.draftServerPriority === 'true') {
            setDraftStatus('Data dari pengiriman terakhir dipulihkan dari server. Perubahan berikutnya akan disimpan sementara di tab ini.');
        }
    }

    const queueDraftSave = () => {
        if (!storage || !draftKey) {
            return;
        }
        setDraftStatus('Perubahan belum tersimpan; draft otomatis disimpan sebentar lagi.');
        window.clearTimeout(saveTimer);
        saveTimer = window.setTimeout(() => {
            saveTimer = null;
            saveDraft();
        }, 500);
    };

    form.addEventListener('input', () => {
        updateProgress();
        queueDraftSave();
    });

    form.addEventListener('change', () => {
        updateProgress();
        queueDraftSave();
    });

    window.addEventListener('pagehide', () => {
        if (saveTimer !== null) {
            window.clearTimeout(saveTimer);
            saveTimer = null;
            saveDraft();
        }
    });

    form.addEventListener('submit', (event) => {
        const confirmation = form.dataset.stageCompleted === 'true'
            ? 'Simpan perubahan pada tahap ini?'
            : 'Selesaikan dan simpan tahap observasi ini? Tahap dapat diperbarui kembali setelah disimpan.';
        if (!window.confirm(confirmation)) {
            event.preventDefault();
            return;
        }

        window.clearTimeout(saveTimer);
        saveTimer = null;
        saveDraft();
    });

    updateProgress();
})();
