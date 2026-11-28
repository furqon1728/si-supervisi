(() => {
    const form = document.getElementById('profile-form');
    const photoInput = document.getElementById('photo');
    const cropEditor = document.getElementById('photo-crop-editor');
    const canvas = document.getElementById('photo-crop-canvas');
    const zoomInput = document.getElementById('photo-crop-zoom');
    const applyButton = document.getElementById('photo-crop-apply');
    const cancelButton = document.getElementById('photo-crop-cancel');
    const cropStatus = document.getElementById('photo-crop-status');
    const profilePhotoDisplay = document.getElementById('profile-photo-display');
    const profilePhotoPlaceholder = document.getElementById('profile-photo-placeholder');
    const removePhotoInput = document.getElementById('remove_photo');
    const signatureInput = document.getElementById('signature');
    const signatureConsent = document.getElementById('signature_consent');

    if (form === null) {
        return;
    }

    if (photoInput !== null && cropEditor !== null && canvas !== null
        && zoomInput !== null && applyButton !== null && cancelButton !== null
        && cropStatus !== null
    ) {
        const context = canvas.getContext('2d');
        const canvasSize = 512;
        canvas.width = canvasSize;
        canvas.height = canvasSize;

        let sourceImage = null;
        let baseScale = 1;
        let zoom = 1;
        let offsetX = 0;
        let offsetY = 0;
        let dragStart = null;
        let previewUrl = null;
        let cropPending = false;
        let imageLoadRequest = 0;
        const initialPhotoUrl = profilePhotoDisplay !== null && !profilePhotoDisplay.hidden
            ? profilePhotoDisplay.src
            : null;

        const restoreSavedPhotoPreview = () => {
            if (profilePhotoDisplay !== null) {
                profilePhotoDisplay.hidden = initialPhotoUrl === null;
                if (initialPhotoUrl !== null) {
                    profilePhotoDisplay.src = initialPhotoUrl;
                }
            }
            if (profilePhotoPlaceholder !== null) {
                profilePhotoPlaceholder.hidden = initialPhotoUrl !== null;
            }
        };

        const clampOffset = (offset, canvasLength, imageLength) => (
            Math.min(0, Math.max(canvasLength - imageLength, offset))
        );

        const drawCrop = () => {
            if (context === null || sourceImage === null) {
                return;
            }

            const scale = baseScale * zoom;
            const imageWidth = sourceImage.naturalWidth * scale;
            const imageHeight = sourceImage.naturalHeight * scale;
            offsetX = clampOffset(offsetX, canvas.width, imageWidth);
            offsetY = clampOffset(offsetY, canvas.height, imageHeight);
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(sourceImage, offsetX, offsetY, imageWidth, imageHeight);
        };

        const initializeCrop = (image) => {
            sourceImage = image;
            zoom = 1;
            baseScale = Math.max(
                canvas.width / sourceImage.naturalWidth,
                canvas.height / sourceImage.naturalHeight
            );
            const imageWidth = sourceImage.naturalWidth * baseScale;
            const imageHeight = sourceImage.naturalHeight * baseScale;
            offsetX = (canvas.width - imageWidth) / 2;
            offsetY = (canvas.height - imageHeight) / 2;
            zoomInput.value = '1';
            cropEditor.hidden = false;
            applyButton.disabled = false;
            cropStatus.textContent = 'Geser gambar untuk memilih bagian yang ingin ditampilkan.';
            drawCrop();
        };

        photoInput.addEventListener('change', () => {
            const file = photoInput.files && photoInput.files[0];
            if (!file) {
                return;
            }

            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                cropEditor.hidden = true;
                cropStatus.textContent = 'Pilih file JPG, PNG, atau WebP.';
                return;
            }

            if (removePhotoInput !== null) {
                removePhotoInput.checked = false;
            }

            const imageUrl = URL.createObjectURL(file);
            const image = new Image();
            imageLoadRequest += 1;
            const currentLoadRequest = imageLoadRequest;
            image.onload = () => {
                URL.revokeObjectURL(imageUrl);
                if (currentLoadRequest !== imageLoadRequest) {
                    return;
                }
                if (image.naturalWidth > 10000 || image.naturalHeight > 10000) {
                    cropEditor.hidden = true;
                    cropStatus.textContent = 'Dimensi foto terlalu besar. Pilih foto yang lebih kecil.';
                    return;
                }
                initializeCrop(image);
            };
            image.onerror = () => {
                URL.revokeObjectURL(imageUrl);
                if (currentLoadRequest !== imageLoadRequest) {
                    return;
                }
                cropEditor.hidden = true;
                cropStatus.textContent = 'Foto tidak dapat dibuka. Pilih file gambar lain.';
            };
            image.src = imageUrl;
        });

        zoomInput.addEventListener('input', () => {
            if (sourceImage === null) {
                return;
            }

            const previousScale = baseScale * zoom;
            const focusX = (canvas.width / 2 - offsetX) / previousScale;
            const focusY = (canvas.height / 2 - offsetY) / previousScale;
            zoom = Number(zoomInput.value);
            const nextScale = baseScale * zoom;
            offsetX = canvas.width / 2 - focusX * nextScale;
            offsetY = canvas.height / 2 - focusY * nextScale;
            drawCrop();
            cropStatus.textContent = 'Posisi crop berubah. Tekan "Gunakan hasil crop" untuk memperbarui pratinjau.';
        });

        canvas.addEventListener('pointerdown', (event) => {
            if (sourceImage === null) {
                return;
            }

            const bounds = canvas.getBoundingClientRect();
            dragStart = {
                pointerId: event.pointerId,
                pointerX: event.clientX,
                pointerY: event.clientY,
                offsetX,
                offsetY,
                scaleX: canvas.width / bounds.width,
                scaleY: canvas.height / bounds.height,
            };
            canvas.setPointerCapture(event.pointerId);
        });

        canvas.addEventListener('pointermove', (event) => {
            if (dragStart === null || event.pointerId !== dragStart.pointerId) {
                return;
            }

            offsetX = dragStart.offsetX + (event.clientX - dragStart.pointerX) * dragStart.scaleX;
            offsetY = dragStart.offsetY + (event.clientY - dragStart.pointerY) * dragStart.scaleY;
            drawCrop();
            cropStatus.textContent = 'Posisi crop berubah. Tekan "Gunakan hasil crop" untuk memperbarui pratinjau.';
        });

        const stopDragging = (event) => {
            if (dragStart !== null && event.pointerId === dragStart.pointerId) {
                dragStart = null;
            }
        };
        canvas.addEventListener('pointerup', stopDragging);
        canvas.addEventListener('pointercancel', stopDragging);

        applyButton.addEventListener('click', () => {
            if (sourceImage === null || context === null) {
                cropStatus.textContent = 'Pilih foto terlebih dahulu untuk melakukan crop.';
                return;
            }

            cropPending = true;
            applyButton.disabled = true;
            canvas.toBlob((blob) => {
                cropPending = false;
                applyButton.disabled = false;
                if (blob === null) {
                    cropStatus.textContent = 'Hasil crop gagal dibuat. Coba pilih foto lain.';
                    return;
                }

                try {
                    const transfer = new DataTransfer();
                    transfer.items.add(new File([blob], 'foto-profil.jpg', {
                        type: 'image/jpeg',
                        lastModified: Date.now(),
                    }));
                    photoInput.files = transfer.files;
                } catch (error) {
                    cropStatus.textContent = 'Browser ini tidak mendukung penggantian file hasil crop. Foto asli tetap dapat diunggah.';
                    return;
                }

                if (previewUrl !== null) {
                    URL.revokeObjectURL(previewUrl);
                }
                previewUrl = URL.createObjectURL(blob);
                if (profilePhotoDisplay !== null) {
                    profilePhotoDisplay.src = previewUrl;
                    profilePhotoDisplay.hidden = false;
                }
                if (profilePhotoPlaceholder !== null) {
                    profilePhotoPlaceholder.hidden = true;
                }
                cropStatus.textContent = 'Crop siap. Pratinjau sudah diperbarui; tekan "Simpan Perubahan" untuk menyimpan foto.';
            }, 'image/jpeg', 0.92);
        });

        cancelButton.addEventListener('click', () => {
            imageLoadRequest += 1;
            sourceImage = null;
            photoInput.value = '';
            cropEditor.hidden = true;
            if (previewUrl !== null) {
                URL.revokeObjectURL(previewUrl);
                previewUrl = null;
            }
            restoreSavedPhotoPreview();
            cropStatus.textContent = 'Crop dibatalkan. Foto yang sudah tersimpan tidak berubah.';
        });

        if (removePhotoInput !== null) {
            removePhotoInput.addEventListener('change', () => {
                if (!removePhotoInput.checked) {
                    restoreSavedPhotoPreview();
                    return;
                }

                photoInput.value = '';
                imageLoadRequest += 1;
                sourceImage = null;
                cropEditor.hidden = true;
                if (previewUrl !== null) {
                    URL.revokeObjectURL(previewUrl);
                    previewUrl = null;
                }
                if (profilePhotoDisplay !== null) {
                    profilePhotoDisplay.hidden = true;
                }
                if (profilePhotoPlaceholder !== null) {
                    profilePhotoPlaceholder.hidden = false;
                }
            });
        }

        form.addEventListener('submit', (event) => {
            if (cropPending) {
                event.preventDefault();
                cropStatus.textContent = 'Tunggu sampai proses crop selesai, lalu simpan perubahan.';
                return;
            }
            if (previewUrl !== null) {
                URL.revokeObjectURL(previewUrl);
            }
        });
    }

    if (signatureInput !== null && signatureConsent !== null) {
        const updateSignatureConsentRequirement = () => {
            const signatureSelected = Boolean(signatureInput.files && signatureInput.files.length > 0);
            signatureConsent.required = signatureSelected;
            signatureConsent.setAttribute('aria-required', String(signatureSelected));
        };

        signatureInput.addEventListener('change', updateSignatureConsentRequirement);
        updateSignatureConsentRequirement();
    }
})();
