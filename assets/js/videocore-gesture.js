(function () {
    'use strict';

    function boot() {
        var root = document.getElementById('videocore-gesture');
        if (!root || root.dataset.videocoreGestureInit === '1') {
            return;
        }
        var cfg = window.videoCoreGesture || getConfigFromDom(root);
        if (!cfg) {
            return;
        }
        root.dataset.videocoreGestureInit = '1';
        init(root, cfg);
    }

    function getConfigFromDom(root) {
        if (!root.dataset.ajaxUrl || !root.dataset.nonce) {
            return null;
        }
        return {
            ajaxUrl: root.dataset.ajaxUrl,
            nonce: root.dataset.nonce,
            maxBytes: parseInt(root.dataset.maxBytes || '0', 10) || 0,
            i18n: {},
        };
    }

    function init(root, cfg) {
        var i18n = cfg.i18n || {};
        var fileInput = document.getElementById('videocore-gesture-file');
        var fileNameEl = document.getElementById('videocore-gesture-file-name');
        var uploadBtn = document.getElementById('videocore-gesture-upload');
        var workspace = document.getElementById('videocore-gesture-workspace');
        var previewWrap = document.getElementById('videocore-gesture-preview-wrap');
        var previewCanvas = document.getElementById('videocore-gesture-preview-canvas');
        var previewImg = document.getElementById('videocore-gesture-preview');
        var frameLabel = document.getElementById('videocore-gesture-frame-label');
        var slider = document.getElementById('videocore-gesture-slider');
        var scrubberTrack = document.getElementById('videocore-gesture-scrubber-track');
        var scrubberProgress = document.getElementById('videocore-gesture-scrubber-progress');
        var frameInput = document.getElementById('videocore-gesture-frame');
        var startInput = document.getElementById('videocore-gesture-start');
        var endInput = document.getElementById('videocore-gesture-end');
        var statusEl = document.getElementById('videocore-gesture-status');
        var errorEl = document.getElementById('videocore-gesture-error');
        var downloadsEl = document.getElementById('videocore-gesture-downloads');
        var segmentsEl = document.getElementById('videocore-gesture-segments');
        var runBtn = document.getElementById('videocore-gesture-run');
        var automateBtn = document.getElementById('videocore-gesture-automate');

        var state = {
            jobId: null,
            totalFrames: 0,
            fps: 30,
            currentFrame: 0,
            previewTimer: null,
            selectedFile: null,
            /* Posterior al script original: preview local en navegador */
            video: null,
            objectUrl: null,
            canvasCtx: previewCanvas ? previewCanvas.getContext('2d') : null,
            localPreviewReady: false,
            seekGeneration: 0,
            previewAbort: null,
            previewCache: {},
            scrubberDragging: false,
            lastRunParams: null,
            fromCue: false,
        };

        function abortServerPreview() {
            if (state.previewAbort) {
                state.previewAbort.abort();
                state.previewAbort = null;
            }
        }

        /** Un solo medio visible: canvas (archivo local) o img (fallback AJAX). */
        function setPreviewMode(mode) {
            if (previewWrap) {
                previewWrap.classList.toggle('videocore-gesture__preview--server-fallback', mode === 'server');
            }
            if (mode === 'local') {
                if (previewImg) {
                    previewImg.removeAttribute('src');
                    previewImg.hidden = true;
                }
            } else if (previewImg) {
                previewImg.hidden = false;
            }
        }

        function setError(msg) {
            if (!errorEl) {
                return;
            }
            if (!msg) {
                errorEl.classList.add('videocore-gesture__error--hidden');
                errorEl.textContent = '';
                return;
            }
            errorEl.textContent = msg;
            errorEl.classList.remove('videocore-gesture__error--hidden');
        }

        function setStatus(msg) {
            if (statusEl) {
                statusEl.textContent = msg || '';
            }
        }

        function parseAjaxResponse(response) {
            return response.text().then(function (text) {
                var trimmed = (text || '').trim();
                if (!trimmed) {
                    throw new Error(
                        i18n.emptyResponse ||
                            'El servidor no devolvió datos (posible timeout de PHP). Acorta el rango o sube max_execution_time en MAMP.',
                    );
                }
                try {
                    return JSON.parse(trimmed);
                } catch (e) {
                    if (trimmed.indexOf('<') === 0) {
                        throw new Error(
                            i18n.htmlResponse ||
                                'Timeout del servidor (MAMP FastCGI ~30 s). Aumenta idle-timeout en httpd.conf o acorta el rango de frames.',
                        );
                    }
                    throw new Error(
                        i18n.badJson ||
                            'Respuesta inválida del servidor. Acorta inicio/fin del video e inténtalo de nuevo.',
                    );
                }
            });
        }

        function clampFrame(frame) {
            var last = Math.max(0, state.totalFrames - 1);
            var n = parseInt(String(frame), 10);
            if (isNaN(n)) {
                n = 0;
            }
            return Math.max(0, Math.min(last, n));
        }

        function scrubberPercent(frame) {
            var last = Math.max(0, state.totalFrames - 1);
            if (last <= 0) {
                return 0;
            }
            return (clampFrame(frame) / last) * 100;
        }

        /** Posterior al script original: indicador visual ancho + progreso */
        function updateScrubberChrome(frame) {
            var pct = scrubberPercent(frame);
            if (scrubberProgress) {
                scrubberProgress.style.width = pct + '%';
            }
            if (scrubberTrack) {
                scrubberTrack.style.setProperty('--videocore-scrubber-pct', pct + '%');
            }
        }

        function syncScrubberUi(frame) {
            frame = clampFrame(frame);
            state.currentFrame = frame;
            if (slider) {
                slider.value = String(frame);
            }
            if (frameInput) {
                frameInput.max = String(Math.max(0, state.totalFrames - 1));
                frameInput.value = String(frame);
            }
            if (frameLabel) {
                frameLabel.textContent = (i18n.frame || 'Frame') + ': ' + frame + ' / ' + Math.max(0, state.totalFrames - 1);
            }
            updateScrubberChrome(frame);
        }

        /** Clic/arrastre en pista ancha: un frame por paso, posición = píxel bajo el puntero */
        function frameFromPointer(clientX) {
            if (!scrubberTrack) {
                return state.currentFrame;
            }
            var rect = scrubberTrack.getBoundingClientRect();
            var last = Math.max(0, state.totalFrames - 1);
            if (rect.width <= 0 || last <= 0) {
                return 0;
            }
            var ratio = (clientX - rect.left) / rect.width;
            ratio = Math.max(0, Math.min(1, ratio));
            return Math.round(ratio * last);
        }

        function bindScrubberPointer() {
            if (!scrubberTrack) {
                return;
            }
            var dragging = false;

            function onPointerMove(ev) {
                if (!dragging) {
                    return;
                }
                schedulePreview(frameFromPointer(ev.clientX));
            }

            scrubberTrack.addEventListener('pointerdown', function (ev) {
                if (ev.button !== 0) {
                    return;
                }
                dragging = true;
                state.scrubberDragging = true;
                scrubberTrack.setPointerCapture(ev.pointerId);
                schedulePreview(frameFromPointer(ev.clientX));
            });
            scrubberTrack.addEventListener('pointermove', onPointerMove);
            scrubberTrack.addEventListener('pointerup', function (ev) {
                dragging = false;
                state.scrubberDragging = false;
                try {
                    scrubberTrack.releasePointerCapture(ev.pointerId);
                } catch (e) {
                    /* ignore */
                }
            });
            scrubberTrack.addEventListener('pointercancel', function () {
                dragging = false;
                state.scrubberDragging = false;
            });
        }

        bindScrubberPointer();

        function disposeLocalPreview() {
            abortServerPreview();
            if (state.video) {
                state.video.removeAttribute('src');
                state.video.load();
                state.video = null;
            }
            if (state.objectUrl) {
                URL.revokeObjectURL(state.objectUrl);
                state.objectUrl = null;
            }
            state.localPreviewReady = false;
            state.seekGeneration++;
            if (previewCanvas && state.canvasCtx) {
                state.canvasCtx.clearRect(0, 0, previewCanvas.width, previewCanvas.height);
            }
            setPreviewMode('local');
        }

        /** Posterior al script original: decodificar frames en el cliente (sin AJAX por frame). */
        function setupLocalPreview(file, fps) {
            disposeLocalPreview();
            if (!file || !previewCanvas || !state.canvasCtx) {
                return;
            }
            abortServerPreview();
            setPreviewMode('local');
            state.fps = fps > 0 ? fps : 30;
            var video = document.createElement('video');
            video.muted = true;
            video.playsInline = true;
            video.preload = 'auto';
            state.objectUrl = URL.createObjectURL(file);
            video.src = state.objectUrl;
            state.video = video;
            video.addEventListener(
                'loadeddata',
                function () {
                    state.localPreviewReady = true;
                    if (previewCanvas && video.videoWidth) {
                        previewCanvas.width = video.videoWidth;
                        previewCanvas.height = video.videoHeight;
                    }
                    showLocalFrame(state.currentFrame);
                },
                { once: true },
            );
            video.load();
        }

        function drawVideoToCanvas() {
            if (!state.video || !previewCanvas || !state.canvasCtx) {
                return;
            }
            setPreviewMode('local');
            state.canvasCtx.drawImage(state.video, 0, 0, previewCanvas.width, previewCanvas.height);
        }

        function showLocalFrame(frame) {
            if (!state.localPreviewReady || !state.video) {
                return false;
            }
            var fps = state.fps || 30;
            var t = frame / fps;
            var gen = ++state.seekGeneration;
            var video = state.video;

            function onSeeked() {
                if (gen !== state.seekGeneration) {
                    return;
                }
                drawVideoToCanvas();
            }

            video.removeEventListener('seeked', video._vcSeekHandler);
            video._vcSeekHandler = onSeeked;
            video.addEventListener('seeked', onSeeked);

            if (Math.abs(video.currentTime - t) < 1 / (fps * 2)) {
                drawVideoToCanvas();
                return true;
            }
            try {
                video.pause();
                video.currentTime = t;
            } catch (e) {
                return false;
            }
            return true;
        }

        function requestPreviewServer(frame) {
            if (!state.jobId || !previewImg || state.selectedFile) {
                return;
            }
            if (state.previewCache[frame]) {
                setPreviewMode('server');
                previewImg.src = state.previewCache[frame];
                return;
            }

            abortServerPreview();
            state.previewAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;

            var fd = new FormData();
            fd.append('action', 'videocore_gesture_preview');
            fd.append('nonce', cfg.nonce);
            fd.append('job_id', state.jobId);
            fd.append('frame', String(frame));

            var opts = { method: 'POST', body: fd, credentials: 'same-origin' };
            if (state.previewAbort) {
                opts.signal = state.previewAbort.signal;
            }

            fetch(cfg.ajaxUrl, opts)
                .then(parseAjaxResponse)
                .then(function (json) {
                    if (!json.success) {
                        return;
                    }
                    if (state.selectedFile) {
                        return;
                    }
                    var url = json.data.preview_url + '&_=' + Date.now();
                    state.previewCache[frame] = url;
                    setPreviewMode('server');
                    previewImg.src = url;
                })
                .catch(function () {});
        }

        function requestPreview(frame) {
            frame = clampFrame(frame);
            syncScrubberUi(frame);
            if (state.selectedFile) {
                if (state.localPreviewReady) {
                    showLocalFrame(frame);
                }
                return;
            }
            if (showLocalFrame(frame)) {
                return;
            }
            requestPreviewServer(frame);
        }

        function schedulePreview(frame) {
            frame = clampFrame(frame);
            syncScrubberUi(frame);
            clearTimeout(state.previewTimer);
            var delay = state.scrubberDragging ? 16 : 48;
            state.previewTimer = setTimeout(function () {
                requestPreview(frame);
            }, delay);
        }

        function nudgeFrame(delta) {
            schedulePreview(clampFrame(state.currentFrame + delta));
        }

        function renderFileLinks(container, files) {
            if (!container || !files || !files.length) {
                return;
            }
            container.classList.remove('videocore-gesture__downloads--hidden');
            container.innerHTML = '';
            files.forEach(function (file) {
                var li = document.createElement('li');
                var a = document.createElement('a');
                a.href = file.url;
                a.textContent = file.name;
                a.setAttribute('download', '');
                li.appendChild(a);
                container.appendChild(li);
            });
        }

        function renderDownloadLinks(files) {
            renderFileLinks(downloadsEl, files);
        }

        function renderSegmentLinks(files) {
            renderFileLinks(segmentsEl, files);
        }

        function automateStatusMessage(data) {
            if (!data) {
                return i18n.automateProcessing || 'Procesando…';
            }
            if (data.message) {
                return data.message;
            }
            if (data.phase === 'trim') {
                return i18n.automatePhaseTrim || 'Recortando…';
            }
            if (data.phase === 'automate' || data.phase === 'queued') {
                return i18n.automatePhaseAutomate || i18n.automateProcessing;
            }
            return i18n.automateProcessing || 'Procesando…';
        }

        function pollAutomateJob(attempt) {
            var maxAttempts = 2400;
            if (!state.jobId || attempt >= maxAttempts) {
                setError(i18n.error || 'Error');
                if (automateBtn) {
                    automateBtn.disabled = false;
                }
                return;
            }

            var fd = new FormData();
            fd.append('action', 'videocore_gesture_automate_poll');
            fd.append('nonce', cfg.nonce);
            fd.append('job_id', state.jobId);

            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(parseAjaxResponse)
                .then(function (json) {
                    if (!json.success || !json.data) {
                        throw new Error(i18n.error);
                    }
                    var data = json.data;
                    if (data.state === 'done') {
                        setError('');
                        setStatus(data.message || i18n.automateDone || 'Segmentos listos.');
                        renderSegmentLinks(data.segment_files || []);
                        if (typeof data.final_end === 'number' && endInput) {
                            endInput.value = String(data.final_end);
                            syncScrubberUi(data.final_end);
                        }
                        if (automateBtn) {
                            automateBtn.disabled = false;
                        }
                        return;
                    }
                    if (data.state === 'error') {
                        setError(data.message || i18n.error);
                        if (automateBtn) {
                            automateBtn.disabled = false;
                        }
                        return;
                    }
                    setStatus(automateStatusMessage(data));
                    setTimeout(function () {
                        pollAutomateJob(attempt + 1);
                    }, 3000);
                })
                .catch(function (err) {
                    setError(err.message || i18n.error);
                    if (automateBtn) {
                        automateBtn.disabled = false;
                    }
                });
        }

        /** Si FastCGI corta la respuesta pero Python ya escribió manifest.json */
        function pollJobOutput(attempt, lastErr) {
            var maxAttempts = 120;
            if (!state.jobId || attempt >= maxAttempts) {
                setError(lastErr || i18n.error);
                if (runBtn) {
                    runBtn.disabled = false;
                }
                return;
            }

            var fd = new FormData();
            fd.append('action', 'videocore_gesture_check_output');
            fd.append('nonce', cfg.nonce);
            fd.append('job_id', state.jobId);
            if (state.lastRunParams) {
                fd.append('start', String(state.lastRunParams.start));
                fd.append('end', String(state.lastRunParams.end));
                fd.append('method', state.lastRunParams.method);
                fd.append('grid', String(state.lastRunParams.grid));
                fd.append('scale', String(state.lastRunParams.scale));
                fd.append('alpha', String(state.lastRunParams.alpha));
                fd.append('tik', String(state.lastRunParams.tik));
            }

            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(parseAjaxResponse)
                .then(function (json) {
                    if (json.success && json.data && json.data.ready && json.data.files && json.data.files.length) {
                        setError('');
                        setStatus(i18n.successRecovered || i18n.success || 'Listo.');
                        renderDownloadLinks(json.data.files);
                        if (runBtn) {
                            runBtn.disabled = false;
                        }
                        return;
                    }
                    setTimeout(function () {
                        pollJobOutput(attempt + 1, lastErr);
                    }, 3000);
                })
                .catch(function () {
                    setTimeout(function () {
                        pollJobOutput(attempt + 1, lastErr);
                    }, 3000);
                });
        }

        if (fileInput) {
            fileInput.addEventListener('change', function () {
                if (!fileInput.files || !fileInput.files.length) {
                    state.selectedFile = null;
                    disposeLocalPreview();
                    if (uploadBtn) {
                        uploadBtn.disabled = true;
                    }
                    return;
                }
                var f = fileInput.files[0];
                state.selectedFile = f;
                state.fromCue = false;
                if (fileNameEl) {
                    fileNameEl.textContent = f.name;
                }
                if (uploadBtn) {
                    uploadBtn.disabled = false;
                }
                setError('');
            });
        }

        function beginUpload() {
            if (!state.selectedFile) {
                setError(i18n.selectFile || 'Selecciona un archivo.');
                return;
            }
            if (cfg.maxBytes && state.selectedFile.size > cfg.maxBytes) {
                setError(i18n.tooLarge || 'Archivo demasiado grande.');
                return;
            }
            var fd = new FormData();
            fd.append('action', 'videocore_gesture_upload');
            fd.append('nonce', cfg.nonce);
            fd.append('videocore_gesture_file', state.selectedFile);

            if (uploadBtn) {
                uploadBtn.disabled = true;
            }
            var recorded = /\.webm$/i.test(state.selectedFile.name || '');
            setStatus(recorded ? (i18n.preparingRecording || 'Subiendo y preparando la toma…') : (i18n.uploading || 'Subiendo…'));
            setError('');

            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(parseAjaxResponse)
                .then(function (json) {
                    if (!json.success) {
                        throw new Error((json.data && json.data.message) || i18n.error);
                    }
                    state.jobId = json.data.job_id;
                    state.totalFrames = json.data.total_frames || 0;
                    state.previewCache = {};
                    var last = Math.max(0, state.totalFrames - 1);
                    var fromCue = state.fromCue;
                    state.fromCue = false;
                    var startFrame = 0;
                    var endFrame = fromCue ? last : Math.min(last, 120);
                    var cueStatus = fromCue
                        ? (i18n.cuePending || 'Inicio en el sonido. Al segmentar, el final queda en el primer valle de 5 segundos.')
                        : '';
                    if (slider) {
                        slider.min = '0';
                        slider.max = String(last);
                        slider.step = '1';
                        slider.value = '0';
                    }
                    if (startInput) {
                        startInput.max = String(last);
                        startInput.value = String(startFrame);
                    }
                    if (endInput) {
                        endInput.max = String(last);
                        endInput.value = String(endFrame);
                    }
                    if (workspace) {
                        workspace.classList.remove('videocore-gesture__workspace--hidden');
                    }
                    setupLocalPreview(state.selectedFile, parseFloat(json.data.fps) || 30);
                    setStatus(cueStatus);
                    syncScrubberUi(0);
                })
                .catch(function (err) {
                    setError(err.message || i18n.error);
                    if (uploadBtn) {
                        uploadBtn.disabled = false;
                    }
                });
        }

        if (uploadBtn) {
            uploadBtn.addEventListener('click', beginUpload);
        }

        if (slider) {
            slider.addEventListener('input', function () {
                var f = parseInt(slider.value, 10) || 0;
                schedulePreview(f);
            });
        }

        if (frameInput) {
            frameInput.addEventListener('change', function () {
                schedulePreview(parseInt(frameInput.value, 10) || 0);
            });
            frameInput.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') {
                    ev.preventDefault();
                    schedulePreview(parseInt(frameInput.value, 10) || 0);
                }
            });
        }

        var dec10 = document.getElementById('videocore-gesture-frame-dec10');
        var dec1 = document.getElementById('videocore-gesture-frame-dec1');
        var inc1 = document.getElementById('videocore-gesture-frame-inc1');
        var inc10 = document.getElementById('videocore-gesture-frame-inc10');
        if (dec10) {
            dec10.addEventListener('click', function () {
                nudgeFrame(-10);
            });
        }
        if (dec1) {
            dec1.addEventListener('click', function () {
                nudgeFrame(-1);
            });
        }
        if (inc1) {
            inc1.addEventListener('click', function () {
                nudgeFrame(1);
            });
        }
        if (inc10) {
            inc10.addEventListener('click', function () {
                nudgeFrame(10);
            });
        }

        var setStart = document.getElementById('videocore-gesture-set-start');
        var setEnd = document.getElementById('videocore-gesture-set-end');
        if (setStart && startInput) {
            setStart.addEventListener('click', function () {
                startInput.value = String(state.currentFrame);
            });
        }
        if (setEnd && endInput) {
            setEnd.addEventListener('click', function () {
                endInput.value = String(state.currentFrame);
            });
        }

        if (runBtn) {
            runBtn.addEventListener('click', function () {
                if (!state.jobId) {
                    return;
                }
                var start = parseInt(startInput && startInput.value, 10) || 0;
                var end = parseInt(endInput && endInput.value, 10) || 0;
                if (end < start) {
                    setError('El frame final debe ser >= inicio.');
                    return;
                }

                var methodVal = document.getElementById('videocore-gesture-method').value;
                state.lastRunParams = {
                    start: start,
                    end: end,
                    method: methodVal,
                    grid: document.getElementById('videocore-gesture-grid').value,
                    scale: document.getElementById('videocore-gesture-scale').value,
                    alpha: document.getElementById('videocore-gesture-alpha').value,
                    tik: document.getElementById('videocore-gesture-tik').value,
                };

                var fd = new FormData();
                fd.append('action', 'videocore_gesture_run');
                fd.append('nonce', cfg.nonce);
                fd.append('job_id', state.jobId);
                fd.append('start', String(start));
                fd.append('end', String(end));
                fd.append('method', methodVal);
                fd.append('grid', state.lastRunParams.grid);
                fd.append('scale', state.lastRunParams.scale);
                fd.append('alpha', state.lastRunParams.alpha);
                fd.append('tik', state.lastRunParams.tik);

                runBtn.disabled = true;
                setStatus(i18n.processing || 'Procesando…');
                setError('');
                if (downloadsEl) {
                    downloadsEl.classList.add('videocore-gesture__downloads--hidden');
                    downloadsEl.innerHTML = '';
                }

                fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(parseAjaxResponse)
                    .then(function (json) {
                        if (!json.success) {
                            throw new Error((json.data && json.data.message) || i18n.error);
                        }
                        setStatus(
                            json.data && json.data.recovered
                                ? i18n.successRecovered || i18n.success || 'Listo.'
                                : i18n.success || 'Listo.',
                        );
                        renderDownloadLinks(json.data.files);
                        runBtn.disabled = false;
                    })
                    .catch(function (err) {
                        setError('');
                        setStatus(i18n.waitingOutput || 'Comprobando archivos en el servidor…');
                        pollJobOutput(0, err.message || i18n.error);
                    });
            });
        }

        if (automateBtn) {
            automateBtn.addEventListener('click', function () {
                if (!state.jobId) {
                    return;
                }
                var start = parseInt(startInput && startInput.value, 10) || 0;
                var end = parseInt(endInput && endInput.value, 10) || 0;
                if (end < start) {
                    setError('El frame final debe ser >= inicio.');
                    return;
                }

                var fd = new FormData();
                fd.append('action', 'videocore_gesture_automate_start');
                fd.append('nonce', cfg.nonce);
                fd.append('job_id', state.jobId);
                fd.append('start', String(start));
                fd.append('end', String(end));

                automateBtn.disabled = true;
                setError('');
                setStatus(i18n.automateProcessing || 'Procesando…');
                if (segmentsEl) {
                    segmentsEl.classList.add('videocore-gesture__downloads--hidden');
                    segmentsEl.innerHTML = '';
                }

                fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(parseAjaxResponse)
                    .then(function (json) {
                        if (!json.success) {
                            throw new Error((json.data && json.data.message) || i18n.error);
                        }
                        pollAutomateJob(0);
                    })
                .catch(function (err) {
                    setError(err.message || i18n.error);
                    automateBtn.disabled = false;
                });
            });
        }

        initCameraRecorder();

        function initCameraRecorder() {
            var sources = document.getElementById('videocore-gesture-sources');
            var ask = document.getElementById('videocore-gesture-cam-ask');
            var denied = document.getElementById('videocore-gesture-cam-denied');
            var deniedText = document.getElementById('videocore-gesture-cam-denied-text');
            var session = document.getElementById('videocore-gesture-cam');
            var preview = document.getElementById('videocore-gesture-cam-preview');
            var camView = document.getElementById('videocore-gesture-cam-view');
            var guide = document.getElementById('videocore-gesture-cam-guide');
            var guideBox = document.getElementById('videocore-gesture-cam-guide-box');
            var guideHint = document.getElementById('videocore-gesture-cam-guide-hint');
            var guideToggle = document.getElementById('videocore-gesture-cam-guide-toggle');
            var guideCheck = document.getElementById('videocore-gesture-cam-guide-check');
            var guideLabel = document.getElementById('videocore-gesture-cam-guide-label');
            var recBadge = document.getElementById('videocore-gesture-cam-rec');
            var timeEl = document.getElementById('videocore-gesture-cam-time');
            var countEl = document.getElementById('videocore-gesture-cam-count');
            var camStatus = document.getElementById('videocore-gesture-cam-status');
            var deviceLabel = document.getElementById('videocore-gesture-cam-device-label');
            var deviceSelect = document.getElementById('videocore-gesture-cam-device');
            var mainBtn = document.getElementById('videocore-gesture-cam-main');
            var secondaryBtn = document.getElementById('videocore-gesture-cam-secondary');
            var openBtn = document.getElementById('videocore-gesture-open-cam');
            if (!sources || !ask || !session || !preview || !mainBtn || !secondaryBtn || !openBtn) {
                return;
            }

            var lead = document.getElementById('videocore-gesture-cam-lead');
            var allowBtn = document.getElementById('videocore-gesture-cam-allow');
            var cancelBtn = document.getElementById('videocore-gesture-cam-cancel');
            var retryBtn = document.getElementById('videocore-gesture-cam-retry');
            var backBtn = document.getElementById('videocore-gesture-cam-back');
            if (lead) {
                lead.textContent = i18n.camLead || '';
            }
            if (allowBtn) {
                allowBtn.textContent = i18n.camContinue || 'Continuar';
            }
            if (cancelBtn) {
                cancelBtn.textContent = i18n.camCancel || 'Cancelar';
            }
            if (retryBtn) {
                retryBtn.textContent = i18n.camRetry || 'Reintentar';
            }
            if (backBtn) {
                backBtn.textContent = 'Seleccionar MP4';
            }
            if (guideLabel) {
                guideLabel.textContent = i18n.camGuideShow || 'Ver guía del corte';
            }
            if (guideHint) {
                guideHint.textContent = i18n.camGuide || '';
            }
            if (guideBox) {
                var mark = cfg.guide || { x: 0.52, y: 0.50, w: 0.14, h: 0.10 };
                guideBox.style.left = ((mark.x - mark.w / 2) * 100) + '%';
                guideBox.style.top = ((mark.y - mark.h / 2) * 100) + '%';
                guideBox.style.width = (mark.w * 100) + '%';
                guideBox.style.height = (mark.h * 100) + '%';
            }

            var mode = 'live';
            var stream = null;
            var recorder = null;
            var chunks = [];
            var startedAt = 0;
            var elapsedMs = 0;
            var timer = null;
            var reviewUrl = null;
            var hitLimit = false;
            var mimeType = '';
            var stopping = false;
            var disposed = false;
            var countdownTimer = null;
            var countdownLeft = 0;
            var audioCtx = null;

            function showPanel(name) {
                if (sources) {
                    sources.hidden = name !== 'sources';
                }
                ask.hidden = name !== 'ask';
                if (denied) {
                    denied.hidden = name !== 'denied';
                }
                session.hidden = name !== 'session';
            }

            function formatTime(ms) {
                var total = Math.max(0, Math.round(ms / 1000));
                var minutes = Math.floor(total / 60);
                var seconds = total % 60;
                return String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
            }

            function setCamStatus(text) {
                if (camStatus) {
                    camStatus.textContent = text || '';
                }
            }

            function pickMime() {
                if (typeof MediaRecorder === 'undefined' || !MediaRecorder.isTypeSupported) {
                    return '';
                }
                var types = ['video/webm;codecs=vp8', 'video/webm;codecs=vp9', 'video/webm', 'video/mp4'];
                for (var i = 0; i < types.length; i++) {
                    if (MediaRecorder.isTypeSupported(types[i])) {
                        return types[i];
                    }
                }
                return '';
            }

            function stopStream() {
                if (!stream) {
                    return;
                }
                stream.getTracks().forEach(function (track) {
                    track.stop();
                });
                stream = null;
            }

            function revokeReview() {
                if (reviewUrl) {
                    URL.revokeObjectURL(reviewUrl);
                    reviewUrl = null;
                }
            }

            function isFrontTrack(track) {
                var settings = track.getSettings ? track.getSettings() : {};
                if (settings.facingMode === 'environment') {
                    return false;
                }
                if (settings.facingMode === 'user') {
                    return true;
                }
                var label = (track.label || '').toLowerCase();
                if (/back|trasera|rear|environment/.test(label)) {
                    return false;
                }
                return true;
            }

            function layoutGuide() {
                if (!guide || !preview) {
                    return;
                }
                var vw = preview.videoWidth;
                var vh = preview.videoHeight;
                var sw = preview.clientWidth;
                var sh = preview.clientHeight;
                if (!vw || !vh || !sw || !sh) {
                    guide.style.left = '0px';
                    guide.style.top = '0px';
                    guide.style.width = '100%';
                    guide.style.height = '100%';
                    return;
                }
                var scale = Math.min(sw / vw, sh / vh);
                var dw = vw * scale;
                var dh = vh * scale;
                guide.style.left = ((sw - dw) / 2) + 'px';
                guide.style.top = ((sh - dh) / 2) + 'px';
                guide.style.width = dw + 'px';
                guide.style.height = dh + 'px';
            }

            function syncGuide() {
                var framing = mode === 'live' || mode === 'recording' || mode === 'countdown';
                var show = framing && (!guideCheck || guideCheck.checked);
                if (guide) {
                    guide.hidden = !show;
                }
                if (guideHint) {
                    guideHint.hidden = !show;
                }
                if (guideToggle) {
                    guideToggle.hidden = !framing;
                }
                if (show) {
                    layoutGuide();
                }
            }

            function applyMirror() {
                var track = stream && stream.getVideoTracks()[0];
                var mirror = !!(track && isFrontTrack(track) && mode !== 'review');
                if (camView) {
                    camView.classList.toggle('is-mirror', mirror);
                }
                syncGuide();
            }

            function showDenied(message) {
                stopStream();
                if (deniedText) {
                    deniedText.textContent = message;
                }
                showPanel('denied');
            }

            function fillDevices() {
                if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices || !deviceSelect) {
                    return Promise.resolve();
                }
                return navigator.mediaDevices.enumerateDevices().then(function (devices) {
                    var videos = devices.filter(function (device) {
                        return device.kind === 'videoinput';
                    });
                    var current = stream && stream.getVideoTracks()[0];
                    var currentId = current && current.getSettings ? current.getSettings().deviceId : '';
                    deviceSelect.innerHTML = '';
                    videos.forEach(function (device, index) {
                        var option = document.createElement('option');
                        option.value = device.deviceId;
                        option.textContent = device.label || ((index === 0) ? (i18n.camFront || 'Frontal') : (i18n.camBack || 'Trasera'));
                        deviceSelect.appendChild(option);
                    });
                    if (currentId) {
                        deviceSelect.value = currentId;
                    }
                    if (deviceLabel) {
                        deviceLabel.hidden = videos.length < 2;
                    }
                }).catch(function () {});
            }

            function recordingProfile() {
                var budget = cfg.maxBytes ? cfg.maxBytes * 0.8 : 8 * 1024 * 1024;
                var bits = Math.floor((budget * 8) / 30);
                bits = Math.max(400000, Math.min(2500000, bits));
                return {
                    bits: bits,
                    width: bits >= 1500000 ? 1280 : 640,
                    height: bits >= 1500000 ? 720 : 480,
                };
            }

            function openStream(deviceId) {
                var profile = recordingProfile();
                var video = deviceId
                    ? { deviceId: { exact: deviceId }, width: { ideal: profile.width }, height: { ideal: profile.height } }
                    : { facingMode: 'user', width: { ideal: profile.width }, height: { ideal: profile.height } };
                return navigator.mediaDevices.getUserMedia({ audio: false, video: video }).then(function (next) {
                    stopStream();
                    stream = next;
                    preview.srcObject = stream;
                    preview.controls = false;
                    preview.muted = true;
                    revokeReview();
                    preview.removeAttribute('src');
                    mode = 'live';
                    applyMirror();
                    return preview.play().catch(function () {});
                });
            }

            function ensureAudio() {
                var AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) {
                    return null;
                }
                if (!audioCtx) {
                    audioCtx = new AudioCtx();
                }
                if (audioCtx.state === 'suspended') {
                    audioCtx.resume().catch(function () {});
                }
                return audioCtx;
            }

            function playTone(freq, duration) {
                var ctx = ensureAudio();
                if (!ctx) {
                    return;
                }
                var now = ctx.currentTime;
                var osc = ctx.createOscillator();
                var gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(freq, now);
                gain.gain.setValueAtTime(0.0001, now);
                gain.gain.exponentialRampToValueAtTime(0.18, now + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + duration + 0.02);
            }

            function clearCountdown() {
                if (countdownTimer) {
                    clearTimeout(countdownTimer);
                    countdownTimer = null;
                }
                countdownLeft = 0;
                if (countEl) {
                    countEl.hidden = true;
                    countEl.textContent = '';
                }
            }

            function showCountStep() {
                if (disposed || mode !== 'countdown') {
                    return;
                }
                if (countdownLeft <= 0) {
                    if (countEl) {
                        countEl.hidden = true;
                        countEl.textContent = '';
                    }
                    playTone(880, 0.32);
                    startRecording();
                    return;
                }
                if (countEl) {
                    countEl.hidden = false;
                    countEl.textContent = String(countdownLeft);
                }
                playTone(520, 0.08);
                countdownLeft -= 1;
                countdownTimer = setTimeout(showCountStep, 1000);
            }

            function startCountdown() {
                if (mode !== 'live' || !stream) {
                    return;
                }
                ensureAudio();
                mode = 'countdown';
                countdownLeft = 3;
                if (recBadge) {
                    recBadge.hidden = true;
                }
                if (deviceSelect) {
                    deviceSelect.disabled = true;
                }
                mainBtn.disabled = true;
                secondaryBtn.hidden = false;
                secondaryBtn.textContent = i18n.camCancel || 'Cancelar';
                setCamStatus(i18n.camCountdown || 'Cuenta regresiva. En el sonido, inserta la aguja.');
                syncGuide();
                showCountStep();
            }

            function paintLive() {
                mode = 'live';
                clearCountdown();
                if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
                elapsedMs = 0;
                hitLimit = false;
                if (recBadge) {
                    recBadge.hidden = true;
                }
                if (timeEl) {
                    timeEl.textContent = '00:00';
                }
                if (deviceSelect) {
                    deviceSelect.disabled = false;
                }
                mainBtn.disabled = false;
                mainBtn.textContent = i18n.camStart || 'Iniciar grabación';
                mainBtn.classList.remove('videocore-gesture__btn--stop');
                mainBtn.classList.add('videocore-gesture__btn--camera');
                secondaryBtn.hidden = false;
                secondaryBtn.textContent = i18n.camClose || 'Cerrar cámara';
                setCamStatus(i18n.camReady || 'Cámara lista.');
                applyMirror();
            }

            function paintReview() {
                mode = 'review';
                clearCountdown();
                if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
                if (recBadge) {
                    recBadge.hidden = true;
                }
                if (deviceLabel) {
                    deviceLabel.hidden = true;
                }
                if (timeEl) {
                    timeEl.textContent = formatTime(elapsedMs);
                }
                mainBtn.disabled = false;
                mainBtn.textContent = i18n.camUse || 'Usar esta toma';
                mainBtn.classList.remove('videocore-gesture__btn--stop');
                mainBtn.classList.add('videocore-gesture__btn--camera');
                secondaryBtn.hidden = false;
                secondaryBtn.textContent = i18n.camAgain || 'Grabar otra';
                setCamStatus(hitLimit ? (i18n.camLimit || '') : (i18n.camReview || 'Toma lista.'));
                if (camView) {
                    camView.classList.remove('is-mirror');
                }
                syncGuide();
            }

            function stopRecording(fromLimit) {
                if (stopping || !recorder || recorder.state === 'inactive') {
                    return;
                }
                stopping = true;
                hitLimit = !!fromLimit;
                elapsedMs = Date.now() - startedAt;
                try {
                    recorder.stop();
                } catch (e) {
                    stopping = false;
                }
            }

            function startRecording() {
                mimeType = pickMime();
                if (!mimeType || !stream) {
                    showDenied(i18n.camUnsupported || 'Este navegador no puede grabar video.');
                    return;
                }
                chunks = [];
                stopping = false;
                hitLimit = false;
                var bitsPerSecond = recordingProfile().bits;
                try {
                    recorder = new MediaRecorder(stream, { mimeType: mimeType, videoBitsPerSecond: bitsPerSecond });
                } catch (e) {
                    showDenied(i18n.camUnsupported || 'Este navegador no puede grabar video.');
                    return;
                }
                var maxBytes = cfg.maxBytes || 0;
                recorder.ondataavailable = function (event) {
                    if (!event.data || !event.data.size) {
                        return;
                    }
                    chunks.push(event.data);
                    if (!maxBytes) {
                        return;
                    }
                    var total = 0;
                    chunks.forEach(function (chunk) {
                        total += chunk.size;
                    });
                    if (total >= maxBytes * 0.9) {
                        stopRecording(true);
                    }
                };
                recorder.onstop = function () {
                    stopping = false;
                    if (disposed) {
                        return;
                    }
                    if (timer) {
                        clearInterval(timer);
                        timer = null;
                    }
                    stopStream();
                    var blob = new Blob(chunks, { type: mimeType });
                    chunks = [];
                    if (blob.size < 1024) {
                        setError(i18n.camEmpty || 'La toma está vacía. Graba de nuevo.');
                        showPanel('ask');
                        return;
                    }
                    revokeReview();
                    reviewUrl = URL.createObjectURL(blob);
                    preview.srcObject = null;
                    preview.src = reviewUrl;
                    preview.controls = true;
                    preview.muted = true;
                    preview.play().catch(function () {});
                    recorder._blob = blob;
                    paintReview();
                };
                mode = 'recording';
                if (recBadge) {
                    recBadge.hidden = false;
                }
                if (deviceSelect) {
                    deviceSelect.disabled = true;
                }
                secondaryBtn.hidden = true;
                mainBtn.disabled = false;
                mainBtn.textContent = i18n.camStop || 'Detener';
                mainBtn.classList.remove('videocore-gesture__btn--camera');
                mainBtn.classList.add('videocore-gesture__btn--stop');
                setCamStatus(i18n.camRecording || 'Grabando.');
                syncGuide();
                startedAt = Date.now();
                if (timeEl) {
                    timeEl.textContent = '00:00';
                }
                timer = setInterval(function () {
                    elapsedMs = Date.now() - startedAt;
                    if (timeEl) {
                        timeEl.textContent = formatTime(elapsedMs);
                    }
                    if (maxBytes) {
                        var maxMs = Math.floor((maxBytes * 0.85) / (bitsPerSecond / 8) * 1000);
                        if (elapsedMs >= maxMs) {
                            stopRecording(true);
                        }
                    }
                }, 250);
                recorder.start(1000);
            }

            function releaseCamera() {
                disposed = true;
                clearCountdown();
                if (recorder && recorder.state === 'recording') {
                    try {
                        recorder.stop();
                    } catch (e) {}
                }
                recorder = null;
                if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
                stopStream();
                revokeReview();
                preview.srcObject = null;
                preview.removeAttribute('src');
                preview.controls = false;
                showPanel('sources');
            }

            function requestCamera(deviceId) {
                disposed = false;
                if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    showDenied(i18n.camInsecure || 'La cámara solo está disponible en HTTPS o en localhost.');
                    return;
                }
                mimeType = pickMime();
                if (!mimeType) {
                    showDenied(i18n.camUnsupported || 'Este navegador no puede grabar video.');
                    return;
                }
                openStream(deviceId).then(function () {
                    showPanel('session');
                    paintLive();
                    return fillDevices();
                }).catch(function (err) {
                    var name = err && err.name;
                    if (name === 'NotFoundError' || name === 'OverconstrainedError') {
                        showDenied(i18n.camNoDevice || 'No se encontró una cámara.');
                        return;
                    }
                    showDenied(i18n.camDenied || 'El navegador bloqueó la cámara.');
                });
            }

            openBtn.addEventListener('click', function () {
                setError('');
                showPanel('ask');
            });
            if (cancelBtn) {
                cancelBtn.addEventListener('click', function () {
                    showPanel('sources');
                });
            }
            if (allowBtn) {
                allowBtn.addEventListener('click', function () {
                    requestCamera('');
                });
            }
            if (retryBtn) {
                retryBtn.addEventListener('click', function () {
                    showPanel('ask');
                });
            }
            if (backBtn) {
                backBtn.addEventListener('click', function () {
                    showPanel('sources');
                });
            }
            if (deviceSelect) {
                deviceSelect.addEventListener('change', function () {
                    if (mode !== 'live' || !deviceSelect.value) {
                        return;
                    }
                    requestCamera(deviceSelect.value);
                });
            }
            mainBtn.addEventListener('click', function () {
                if (mode === 'live') {
                    startCountdown();
                    return;
                }
                if (mode === 'recording') {
                    stopRecording(false);
                    return;
                }
                if (!recorder || !recorder._blob) {
                    return;
                }
                var blob = recorder._blob;
                var ext = /mp4/i.test(blob.type || mimeType) ? 'mp4' : 'webm';
                var file = new File([blob], 'grabacion.' + ext, { type: blob.type || mimeType });
                state.selectedFile = file;
                state.fromCue = true;
                if (fileNameEl) {
                    fileNameEl.textContent = file.name;
                }
                releaseCamera();
                beginUpload();
            });
            secondaryBtn.addEventListener('click', function () {
                if (mode === 'countdown') {
                    clearCountdown();
                    paintLive();
                    return;
                }
                if (mode === 'review') {
                    requestCamera(deviceSelect && deviceSelect.value ? deviceSelect.value : '');
                    return;
                }
                releaseCamera();
            });
            if (guideCheck) {
                guideCheck.addEventListener('change', syncGuide);
            }
            preview.addEventListener('loadedmetadata', layoutGuide);
            preview.addEventListener('resize', layoutGuide);
            window.addEventListener('resize', layoutGuide);
            window.addEventListener('pagehide', releaseCamera);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
