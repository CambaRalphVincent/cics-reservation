

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.start();

function enableEquipmentQrLookup(form) {
    const startButton = form.querySelector('[data-camera-start]');
    const stopButton = form.querySelector('[data-camera-stop]');
    const preview = form.querySelector('[data-camera-preview]');
    const status = form.querySelector('[role="status"]');
    const readyMessage = status.textContent;
    const tokenInput = form.elements.lookup_token;
    let activeScan = null;

    form.hidden = false;
    if (!navigator.mediaDevices?.getUserMedia) {
        startButton.disabled = true;
        status.textContent = 'Camera access is unavailable here. Enter the reservation reference above.';
        return;
    }

    function stopTracks() {
        for (const video of preview.querySelectorAll('video')) {
            video.srcObject?.getTracks().forEach(track => track.stop());
        }
    }

    function cancelScan() {
        if (activeScan) {
            activeScan.abort();
            stopButton.disabled = true;
            status.textContent = 'Camera scan canceled. You can enter the reservation reference above.';
            stopTracks();
        }
    }

    stopButton.addEventListener('click', cancelScan);
    window.addEventListener('pagehide', () => {
        cancelScan();
        status.textContent = readyMessage;
        tokenInput.value = '';
        startButton.disabled = false;
    });

    startButton.addEventListener('click', async () => {
        if (activeScan || startButton.disabled) return;
        const scan = new AbortController();
        activeScan = scan;
        startButton.disabled = true;
        stopButton.disabled = false;
        status.textContent = 'Opening the camera…';
        let token;

        try {
            const { Html5Qrcode, Html5QrcodeSupportedFormats } = await import('html5-qrcode');
            if (scan.signal.aborted) return;
            const scanner = new Html5Qrcode(preview.id, { formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE], verbose: false });
            let finish;
            const finished = new Promise(resolve => { finish = resolve; });
            scan.signal.addEventListener('abort', finish, { once: true });

            await scanner.start({ facingMode: 'environment' }, { fps: 8 }, text => {
                if (activeScan !== scan || scan.signal.aborted || token) return;
                if (!/^[0-9a-f]{64}$/.test(text)) {
                    const message = 'Scan the reservation QR code from the request letter, or enter its reference above.';
                    if (status.textContent !== message) status.textContent = message;
                    return;
                }
                token = text;
                stopButton.disabled = true;
                status.textContent = 'Looking up the reservation…';
                finish();
            });
            if (!scan.signal.aborted && !token) status.textContent = 'Point the camera at the reservation QR code.';
            await finished;
            await scanner.stop();
        } catch {
            stopTracks();
            if (!scan.signal.aborted && !token) {
                status.textContent = 'The camera could not start. Check camera permission or enter the reservation reference above.';
            }
        } finally {
            preview.replaceChildren();
            activeScan = null;
            stopButton.disabled = true;
            startButton.disabled = false;
        }

        if (token && !scan.signal.aborted) {
            startButton.disabled = true;
            tokenInput.value = token;
            form.requestSubmit();
            tokenInput.value = '';
        }
    });
}

document.querySelectorAll('[data-equipment-qr-lookup]').forEach(enableEquipmentQrLookup);
