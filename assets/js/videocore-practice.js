(function () {
    'use strict';

    function boot() {
        var root = document.getElementById('videocore-practice');
        var cfg = window.videoCorePractice;
        if (!root || !cfg || root.dataset.videocorePracticeInit === '1') {
            return;
        }
        root.dataset.videocorePracticeInit = '1';

        var i18n = cfg.i18n || {};
        var video = document.getElementById('videocore-practice-video');
        var view = document.getElementById('videocore-practice-view');
        var guide = document.getElementById('videocore-practice-guide');
        var guideBox = document.getElementById('videocore-practice-guide-box');
        var guideCheck = document.getElementById('videocore-practice-guide-check');
        var guideLabel = document.getElementById('videocore-practice-guide-label');
        var rec = document.getElementById('videocore-practice-rec');
        var timeEl = document.getElementById('videocore-practice-time');
        var countEl = document.getElementById('videocore-practice-count');
        var camera = document.getElementById('videocore-practice-camera');
        var statusEl = document.getElementById('videocore-practice-status');
        var statusText = document.getElementById('videocore-practice-status-text');
        var prepareEl = document.getElementById('videocore-practice-prepare');
        var doneEl = document.getElementById('videocore-practice-done');
        var mainBtn = document.getElementById('videocore-practice-main');
        var secondaryBtn = document.getElementById('videocore-practice-secondary');
        var useBtn = document.getElementById('videocore-practice-use');
        var againBtn = document.getElementById('videocore-practice-again');
        var processing = document.getElementById('videocore-practice-processing');
        var waitLabel = document.getElementById('videocore-practice-wait-label');
        var backBtn = document.getElementById('videocore-practice-back');
        var consoleEl = document.getElementById('videocore-practice-console');
        if (!video || !mainBtn || !camera) {
            return;
        }

        if (guideLabel) {
            guideLabel.textContent = i18n.guide || 'Ver guía del corte';
        }
        if (waitLabel) {
            waitLabel.textContent = i18n.processing || 'Procesando la práctica';
        }
        if (backBtn) {
            backBtn.textContent = i18n.back || 'Volver a la práctica';
        }
        if (guideBox) {
            var mark = cfg.guide || { x: 0.52, y: 0.5, w: 0.14, h: 0.1 };
            guideBox.style.left = ((mark.x - mark.w / 2) * 100) + '%';
            guideBox.style.top = ((mark.y - mark.h / 2) * 100) + '%';
            guideBox.style.width = (mark.w * 100) + '%';
            guideBox.style.height = (mark.h * 100) + '%';
        }

        var mode = 'idle';
        var stream = null;
        var recorder = null;
        var chunks = [];
        var mimeType = '';
        var timer = null;
        var startedAt = 0;
        var countdownTimer = null;
        var countdownLeft = 0;
        var audioCtx = null;
        var reviewUrl = null;
        var lastLog = '';
        var polling = false;
        var pollFailures = 0;

        function markState(next) {
            mode = next;
            root.dataset.state = next;
        }

        function setStatus(text) {
            if (statusText) {
                statusText.textContent = text || '';
                return;
            }
            if (statusEl) {
                statusEl.textContent = text || '';
            }
        }

        function log(text) {
            if (!consoleEl || !text || text === lastLog) {
                return;
            }
            lastLog = text;
            var item = document.createElement('li');
            var now = new Date();
            var stamp = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0') + ':' + String(now.getSeconds()).padStart(2, '0');
            item.textContent = stamp + '  ' + text;
            consoleEl.appendChild(item);
            consoleEl.scrollTop = consoleEl.scrollHeight;
        }

        function showProcessing(on) {
            root.classList.toggle('is-processing', on);
            if (processing) {
                processing.hidden = !on;
            }
            if (on && consoleEl) {
                consoleEl.innerHTML = '';
                lastLog = '';
            }
        }

        function formatTime(ms) {
            var total = Math.max(0, Math.round(ms / 1000));
            var minutes = Math.floor(total / 60);
            var seconds = total % 60;
            return String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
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

        function recordingProfile() {
            var budget = cfg.maxBytes ? cfg.maxBytes * 0.8 : 8 * 1024 * 1024;
            var bits = Math.floor((budget * 8) / 30);
            bits = Math.max(400000, Math.min(2500000, bits));
            return {
                bits: bits,
                width: bits >= 1500000 ? 1280 : 640,
                height: bits >= 1500000 ? 720 : 480
            };
        }

        function isFrontTrack(track) {
            var settings = track.getSettings ? track.getSettings() : {};
            if (settings.facingMode === 'environment') {
                return false;
            }
            if (settings.facingMode === 'user') {
                return true;
            }
            return !/back|trasera|rear|environment/i.test(track.label || '');
        }

        function layoutGuide() {
            if (!guide || !video) {
                return;
            }
            var vw = video.videoWidth;
            var vh = video.videoHeight;
            var sw = video.clientWidth;
            var sh = video.clientHeight;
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
            var framing = mode === 'live' || mode === 'countdown' || mode === 'recording';
            var show = framing && (!guideCheck || guideCheck.checked);
            if (guide) {
                guide.hidden = !show;
            }
            if (guideCheck) {
                guideCheck.disabled = mode === 'countdown' || mode === 'recording';
            }
            if (show) {
                layoutGuide();
            }
        }

        function applyMirror() {
            var track = stream && stream.getVideoTracks()[0];
            var mirror = !!(track && isFrontTrack(track) && mode !== 'review');
            if (view) {
                view.classList.toggle('is-mirror', mirror);
            }
            syncGuide();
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
            if (prepareEl) {
                prepareEl.hidden = true;
            }
        }

        function paintIdle(message) {
            markState(message ? 'error' : 'idle');
            clearCountdown();
            mainBtn.hidden = false;
            mainBtn.disabled = false;
            mainBtn.textContent = i18n.activate || 'Activar cámara';
            mainBtn.classList.remove('videocore-practice__btn--stop');
            mainBtn.classList.add('videocore-practice__btn--primary');
            if (secondaryBtn) {
                secondaryBtn.hidden = true;
            }
            if (useBtn) {
                useBtn.hidden = true;
            }
            if (againBtn) {
                againBtn.hidden = true;
            }
            if (doneEl) {
                doneEl.hidden = true;
            }
            if (rec) {
                rec.hidden = true;
            }
            setStatus(message || '');
            syncGuide();
        }

        function paintLive() {
            markState('live');
            clearCountdown();
            if (timer) {
                clearInterval(timer);
                timer = null;
            }
            if (timeEl) {
                timeEl.textContent = '00:00';
            }
            if (rec) {
                rec.hidden = true;
            }
            camera.disabled = false;
            mainBtn.hidden = false;
            mainBtn.disabled = false;
            mainBtn.textContent = i18n.start || 'Iniciar grabación';
            mainBtn.classList.remove('videocore-practice__btn--stop');
            mainBtn.classList.add('videocore-practice__btn--primary');
            if (secondaryBtn) {
                secondaryBtn.hidden = true;
            }
            if (useBtn) {
                useBtn.hidden = true;
            }
            if (againBtn) {
                againBtn.hidden = true;
            }
            if (doneEl) {
                doneEl.hidden = true;
            }
            video.controls = false;
            setStatus(i18n.logCamera || 'Cámara lista.');
            applyMirror();
        }

        function paintReview() {
            markState('review');
            clearCountdown();
            if (rec) {
                rec.hidden = true;
            }
            camera.disabled = true;
            mainBtn.hidden = true;
            if (secondaryBtn) {
                secondaryBtn.hidden = true;
            }
            if (useBtn) {
                useBtn.hidden = false;
                useBtn.disabled = false;
                useBtn.textContent = i18n.use || 'Usar esta toma';
            }
            if (againBtn) {
                againBtn.hidden = false;
                againBtn.disabled = false;
                againBtn.textContent = i18n.again || 'Repetir';
            }
            if (view) {
                view.classList.remove('is-mirror');
            }
            syncGuide();
            if (doneEl) {
                doneEl.hidden = false;
                doneEl.textContent = i18n.review || 'La grabación terminó. Úsala para el análisis o repite la toma.';
            }
            setStatus(i18n.review || 'La grabación terminó. Úsala para el análisis o repite la toma.');
        }

        function fillDevices() {
            if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
                return Promise.resolve();
            }
            return navigator.mediaDevices.enumerateDevices().then(function (devices) {
                var videos = devices.filter(function (device) {
                    return device.kind === 'videoinput';
                });
                var current = stream && stream.getVideoTracks()[0];
                var currentId = current && current.getSettings ? current.getSettings().deviceId : '';
                camera.innerHTML = '';
                videos.forEach(function (device, index) {
                    var option = document.createElement('option');
                    option.value = device.deviceId;
                    option.textContent = device.label || ((i18n.camera || 'Cámara') + ' ' + (index + 1));
                    camera.appendChild(option);
                });
                if (currentId) {
                    camera.value = currentId;
                }
            }).catch(function () {});
        }

        function openStream(deviceId) {
            var profile = recordingProfile();
            var videoConstraints = deviceId
                ? { deviceId: { exact: deviceId }, width: { ideal: profile.width }, height: { ideal: profile.height } }
                : { facingMode: 'user', width: { ideal: profile.width }, height: { ideal: profile.height } };
            return navigator.mediaDevices.getUserMedia({ audio: false, video: videoConstraints }).then(function (next) {
                stopStream();
                revokeReview();
                stream = next;
                video.srcObject = stream;
                video.controls = false;
                video.muted = true;
                video.removeAttribute('src');
                mode = 'live';
                return video.play().catch(function () {});
            });
        }

        function requestCamera(deviceId) {
            if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                paintIdle(i18n.insecure || 'La cámara solo está disponible en HTTPS o en localhost.');
                return;
            }
            mimeType = pickMime();
            if (!mimeType) {
                paintIdle(i18n.unsupported || 'Este navegador no puede grabar video.');
                return;
            }
            mainBtn.disabled = true;
            openStream(deviceId).then(function () {
                paintLive();
                return fillDevices();
            }).then(function () {
                log(i18n.logCamera || 'Cámara lista.');
            }).catch(function (err) {
                var name = err && err.name;
                if (name === 'NotFoundError' || name === 'OverconstrainedError') {
                    paintIdle(i18n.noDevice || 'No se encontró una cámara.');
                    return;
                }
                paintIdle(i18n.denied || 'El navegador bloqueó la cámara.');
            });
        }

        function stopRecording() {
            if (!recorder || recorder.state === 'inactive') {
                return;
            }
            try {
                recorder.stop();
            } catch (e) {}
        }

        function startRecording() {
            mimeType = pickMime();
            if (!mimeType || !stream) {
                paintIdle(i18n.unsupported || 'Este navegador no puede grabar video.');
                return;
            }
            chunks = [];
            var bitsPerSecond = recordingProfile().bits;
            var maxBytes = cfg.maxBytes || 0;
            try {
                recorder = new MediaRecorder(stream, { mimeType: mimeType, videoBitsPerSecond: bitsPerSecond });
            } catch (e) {
                paintIdle(i18n.unsupported || 'Este navegador no puede grabar video.');
                return;
            }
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
                    stopRecording();
                }
            };
            recorder.onstop = function () {
                if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
                var blob = new Blob(chunks, { type: mimeType });
                chunks = [];
                stopStream();
                if (blob.size < 1024) {
                    setStatus(i18n.empty || 'La toma está vacía.');
                    paintIdle(i18n.empty || 'La toma está vacía.');
                    return;
                }
                revokeReview();
                reviewUrl = URL.createObjectURL(blob);
                video.srcObject = null;
                video.src = reviewUrl;
                video.controls = true;
                video.muted = true;
                video.play().catch(function () {});
                recorder._blob = blob;
                paintReview();
            };
            mode = 'recording';
            markState('recording');
            if (prepareEl) {
                prepareEl.hidden = true;
            }
            if (rec) {
                rec.hidden = false;
            }
            camera.disabled = true;
            mainBtn.hidden = true;
            if (secondaryBtn) {
                secondaryBtn.hidden = false;
                secondaryBtn.disabled = false;
                secondaryBtn.textContent = i18n.stop || 'Detener';
                secondaryBtn.classList.add('videocore-practice__btn--stop');
            }
            if (useBtn) {
                useBtn.hidden = true;
            }
            if (againBtn) {
                againBtn.hidden = true;
            }
            setStatus(i18n.recording || 'Grabando.');
            syncGuide();
            startedAt = Date.now();
            if (timeEl) {
                timeEl.textContent = '00:00';
            }
            timer = setInterval(function () {
                var elapsed = Date.now() - startedAt;
                if (timeEl) {
                    timeEl.textContent = formatTime(elapsed);
                }
                if (maxBytes) {
                    var maxMs = Math.floor((maxBytes * 0.85) / (bitsPerSecond / 8) * 1000);
                    if (elapsed >= maxMs) {
                        stopRecording();
                    }
                }
            }, 250);
            recorder.start(1000);
        }

        function showCountStep() {
            if (mode !== 'countdown') {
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
            if (prepareEl) {
                prepareEl.hidden = false;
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
            markState('countdown');
            countdownLeft = 3;
            camera.disabled = true;
            mainBtn.hidden = true;
            if (secondaryBtn) {
                secondaryBtn.hidden = false;
                secondaryBtn.disabled = false;
                secondaryBtn.textContent = i18n.cancel || 'Cancelar';
                secondaryBtn.classList.remove('videocore-practice__btn--stop');
            }
            setStatus(i18n.countdown || 'Cuenta regresiva.');
            syncGuide();
            showCountStep();
        }

        function readJson(response) {
            return response.text().then(function (text) {
                var body = (text || '').replace(/^\uFEFF/, '').trim();
                try {
                    return JSON.parse(body);
                } catch (e) {
                    var error = new Error(i18n.logRetry || 'El servidor tardó en responder. Sigo esperando el análisis…');
                    error.unreadable = true;
                    throw error;
                }
            });
        }

        function phaseLine(data) {
            if (data && data.message) {
                return data.message;
            }
            if (data && data.phase === 'trim') {
                return i18n.logTrim || 'Recortando el video…';
            }
            if (data && (data.phase === 'automate' || data.phase === 'queued')) {
                return data.phase === 'queued'
                    ? (i18n.logQueue || 'Análisis en cola…')
                    : (i18n.logAnalyze || 'Detectando manos, flujo óptico y gestos…');
            }
            return i18n.processing || 'Procesando…';
        }

        function poll(jobId) {
            if (!polling) {
                return;
            }
            var fd = new FormData();
            fd.append('action', 'videocore_gesture_automate_poll');
            fd.append('nonce', cfg.nonce);
            fd.append('job_id', jobId);
            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(readJson)
                .then(function (json) {
                    if (!json || !json.success || !json.data) {
                        throw new Error(i18n.logError || 'Error');
                    }
                    var data = json.data;
                    if (data.state === 'done') {
                        polling = false;
                        log(data.message || i18n.logDone || 'Segmentos de video generados.');
                        log(i18n.logDone || 'Segmentos de video generados. Abriendo resultados preliminares…');
                        window.setTimeout(function () {
                            try {
                                var url = new URL(cfg.resultsUrl, window.location.href);
                                url.searchParams.set('job', jobId);
                                window.location.href = url.toString();
                            } catch (e) {
                                log(i18n.logError || 'El análisis se detuvo.');
                                if (backBtn) {
                                    backBtn.hidden = false;
                                }
                            }
                        }, 900);
                        return;
                    }
                    if (data.state === 'error') {
                        polling = false;
                        log(data.message || i18n.logError || 'El análisis se detuvo.');
                        if (backBtn) {
                            backBtn.hidden = false;
                        }
                        return;
                    }
                    pollFailures = 0;
                    log(phaseLine(data));
                    window.setTimeout(function () {
                        poll(jobId);
                    }, 3000);
                })
                .catch(function (err) {
                    if (err && err.unreadable && pollFailures < 8) {
                        pollFailures += 1;
                        log(err.message);
                        window.setTimeout(function () {
                            poll(jobId);
                        }, 3000);
                        return;
                    }
                    polling = false;
                    log((err && err.unreadable) ? (i18n.logError || 'El análisis se detuvo.') : ((err && err.message) || i18n.logError || 'El análisis se detuvo.'));
                    if (backBtn) {
                        backBtn.hidden = false;
                    }
                });
        }

        function useTake() {
            if (!recorder || !recorder._blob) {
                return;
            }
            var blob = recorder._blob;
            var ext = /mp4/i.test(blob.type || mimeType) ? 'mp4' : 'webm';
            var file = new File([blob], 'grabacion.' + ext, { type: blob.type || mimeType });
            if (cfg.maxBytes && file.size > cfg.maxBytes) {
                setStatus(i18n.empty || 'La toma es demasiado grande.');
                return;
            }
            showProcessing(true);
            if (backBtn) {
                backBtn.hidden = true;
            }
            log(i18n.logUpload || 'Subiendo la toma…');
            var fd = new FormData();
            fd.append('action', 'videocore_gesture_upload');
            fd.append('nonce', cfg.nonce);
            fd.append('videocore_gesture_file', file);
            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(readJson)
                .then(function (json) {
                    if (!json || !json.success || !json.data) {
                        var message = json && json.data && json.data.message;
                        throw new Error(message || i18n.logError || 'Error');
                    }
                    var jobId = json.data.job_id;
                    var total = json.data.total_frames || 0;
                    var end = Math.max(0, total - 1);
                    log(i18n.logPrepare || 'Toma recibida. Iniciando el análisis en segundo plano…');
                    var startFd = new FormData();
                    startFd.append('action', 'videocore_gesture_automate_start');
                    startFd.append('nonce', cfg.nonce);
                    startFd.append('job_id', jobId);
                    startFd.append('start', '0');
                    startFd.append('end', String(end));
                    return fetch(cfg.ajaxUrl, { method: 'POST', body: startFd, credentials: 'same-origin' })
                        .then(readJson)
                        .then(function (started) {
                            if (!started || !started.success) {
                                var message = started && started.data && started.data.message;
                                throw new Error(message || i18n.logError || 'Error');
                            }
                        })
                        .catch(function (err) {
                            if (!err || !err.unreadable) {
                                throw err;
                            }
                            log(err.message);
                        })
                        .then(function () {
                            pollFailures = 0;
                            polling = true;
                            log(i18n.logQueue || 'Análisis en cola…');
                            poll(jobId);
                        });
                })
                .catch(function (err) {
                    log((err && err.message) || i18n.logError || 'El análisis se detuvo.');
                    if (backBtn) {
                        backBtn.hidden = false;
                    }
                });
        }

        mainBtn.textContent = i18n.activate || 'Activar cámara';
        mainBtn.addEventListener('click', function () {
            if (mode === 'live') {
                startCountdown();
                return;
            }
            requestCamera(camera.value || '');
        });
        if (secondaryBtn) {
            secondaryBtn.addEventListener('click', function () {
                if (mode === 'countdown') {
                    clearCountdown();
                    paintLive();
                    return;
                }
                if (mode === 'recording') {
                    stopRecording();
                }
            });
        }
        if (useBtn) {
            useBtn.addEventListener('click', useTake);
        }
        if (againBtn) {
            againBtn.addEventListener('click', function () {
                requestCamera(camera.value || '');
            });
        }
        if (backBtn) {
            backBtn.addEventListener('click', function () {
                polling = false;
                showProcessing(false);
                requestCamera(camera.value || '');
            });
        }
        camera.addEventListener('change', function () {
            if (mode === 'live' && camera.value) {
                requestCamera(camera.value);
            }
        });
        if (guideCheck) {
            guideCheck.addEventListener('change', syncGuide);
        }
        video.addEventListener('loadedmetadata', layoutGuide);
        window.addEventListener('resize', layoutGuide);
        window.addEventListener('pagehide', function () {
            clearCountdown();
            stopStream();
        });
        window.addEventListener('beforeunload', function (event) {
            if (mode !== 'countdown' && mode !== 'recording') {
                return;
            }
            event.preventDefault();
            event.returnValue = '';
        });
        document.addEventListener('click', function (event) {
            if (mode !== 'countdown' && mode !== 'recording') {
                return;
            }
            var link = event.target.closest('a[href]');
            if (!link || !link.closest('.videocore-shell')) {
                return;
            }
            if (!window.confirm(i18n.leave || 'Si sales ahora, la grabación en curso se perderá. ¿Quieres salir?')) {
                event.preventDefault();
            }
        });

        requestCamera('');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
