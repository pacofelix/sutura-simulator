(function () {
    'use strict';

    function boot() {
        var root = document.getElementById('videocore-upload');
        if (!root || root.dataset.videocoreInit === '1') {
            return;
        }

        var cfg = getConfig(root);
        if (!cfg) {
            return;
        }

        root.dataset.videocoreInit = '1';
        init(root, cfg);
    }

    function getConfig(root) {
        if (window.videoCoreUpload) {
            return window.videoCoreUpload;
        }

        if (!root.dataset.ajaxUrl || !root.dataset.nonce) {
            return null;
        }

        var i18n = {};
        try {
            i18n = JSON.parse(root.dataset.i18n || '{}');
        } catch (e) {
            i18n = {};
        }

        return {
            ajaxUrl: root.dataset.ajaxUrl,
            nonce: root.dataset.nonce,
            maxBytes: parseInt(root.dataset.maxBytes || '0', 10) || 0,
            i18n: i18n,
        };
    }

    function init(root, cfg) {
        var form = document.getElementById('videocore-upload-form');
        var dropzone = document.getElementById('videocore-dropzone');
        var fileInput = document.getElementById('videocore-file');
        var fileNameEl = document.getElementById('videocore-file-name');
        var submitBtn = document.getElementById('videocore-submit');
        var progressWrap = document.getElementById('videocore-progress');
        var progressBar = document.getElementById('videocore-progress-bar');
        var progressText = document.getElementById('videocore-progress-text');
        var resultEl = document.getElementById('videocore-result');
        var errorEl = document.getElementById('videocore-error');

        if (!form || !dropzone || !fileInput || !submitBtn) {
            return;
        }

        var selectedFile = null;

        dropzone.addEventListener('dragover', function (e) {
            e.preventDefault();
            dropzone.classList.add('videocore-upload__dropzone--dragover');
        });

        dropzone.addEventListener('dragleave', function () {
            dropzone.classList.remove('videocore-upload__dropzone--dragover');
        });

        dropzone.addEventListener('drop', function (e) {
            e.preventDefault();
            dropzone.classList.remove('videocore-upload__dropzone--dragover');
            if (e.dataTransfer.files.length) {
                handleFile(e.dataTransfer.files[0]);
            }
        });

        dropzone.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                fileInput.click();
            }
        });

        fileInput.addEventListener('change', function () {
            if (fileInput.files && fileInput.files.length) {
                handleFile(fileInput.files[0]);
            }
        });

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!selectedFile) {
                showError(cfg.i18n.selectFile || 'Please select a file.');
                return;
            }
            uploadFile(selectedFile);
        });

        function isValidMp4(file) {
            var name = file.name.toLowerCase();
            var type = (file.type || '').toLowerCase();
            var validExt = name.endsWith('.mp4') || name.endsWith('.m4v');
            var validType = !type || type === 'video/mp4' || type === 'video/quicktime' || type.indexOf('video/') === 0;

            return validExt && validType;
        }

        function handleFile(file) {
            hideMessages();

            if (!isValidMp4(file)) {
                showError(cfg.i18n.invalidType || 'Only MP4 files are allowed.');
                resetFile();
                return;
            }

            if (cfg.maxBytes > 0 && file.size > cfg.maxBytes) {
                showError(cfg.i18n.tooLarge || 'File is too large.');
                resetFile();
                return;
            }

            selectedFile = file;
            if (fileNameEl) {
                fileNameEl.textContent = file.name;
            }
            dropzone.classList.add('videocore-upload__dropzone--has-file');
            setSubmitEnabled(true);
        }

        function resetFile() {
            selectedFile = null;
            fileInput.value = '';
            if (fileNameEl) {
                fileNameEl.textContent = '';
            }
            dropzone.classList.remove('videocore-upload__dropzone--has-file');
            setSubmitEnabled(false);
        }

        function setSubmitEnabled(enabled) {
            submitBtn.disabled = !enabled;
            if (enabled) {
                submitBtn.removeAttribute('disabled');
                submitBtn.classList.add('videocore-upload__submit--ready');
            } else {
                submitBtn.setAttribute('disabled', 'disabled');
                submitBtn.classList.remove('videocore-upload__submit--ready');
            }
        }

        function uploadFile(file) {
            hideMessages();
            setSubmitEnabled(false);
            progressWrap.classList.remove('videocore-upload__progress--hidden');
            setProgress(0, cfg.i18n.uploading || 'Uploading…');

            var formData = new FormData();
            formData.append('action', 'videocore_upload_video');
            formData.append('nonce', cfg.nonce);
            formData.append('videocore_file', file);

            var xhr = new XMLHttpRequest();
            xhr.open('POST', cfg.ajaxUrl, true);

            xhr.upload.addEventListener('progress', function (e) {
                if (e.lengthComputable) {
                    setProgress(Math.round((e.loaded / e.total) * 80), cfg.i18n.uploading || 'Uploading…');
                }
            });

            xhr.addEventListener('load', function () {
                setProgress(90, cfg.i18n.processing || 'Processing…');

                var raw = xhr.responseText.trim();
                if (raw === '-1' || raw === '0') {
                    finishWithError(cfg.i18n.sessionExpired || 'Session expired. Please reload the page.');
                    return;
                }

                var response;
                try {
                    response = JSON.parse(raw);
                } catch (err) {
                    finishWithError((cfg.i18n.error || 'Error') + (raw ? ': ' + raw.substring(0, 120) : ''));
                    return;
                }

                if (response.success) {
                    setProgress(100, cfg.i18n.success || 'Done');
                    showResult(response.data.metadata);
                    resetFile();
                } else {
                    var msg = (response.data && response.data.message) ? response.data.message : (cfg.i18n.error || 'Error');
                    finishWithError(msg);
                }
            });

            xhr.addEventListener('error', function () {
                finishWithError(cfg.i18n.error || 'Error');
            });

            xhr.send(formData);
        }

        function setProgress(pct, text) {
            if (progressBar) {
                progressBar.style.setProperty('--vc-progress', pct + '%');
            }
            if (progressText) {
                progressText.textContent = text;
            }
        }

        function showResult(meta) {
            progressWrap.classList.add('videocore-upload__progress--hidden');

            if (!meta || !resultEl) {
                return;
            }

            resultEl.innerHTML =
                '<p class="videocore-upload__result-title">' + escapeHtml(cfg.i18n.success || 'Success') + '</p>' +
                '<ul class="videocore-upload__meta-grid">' +
                metaItem(cfg.i18n.file || 'File', meta.video_name) +
                metaItem(cfg.i18n.duration || 'Duration', meta.duration_seconds + ' ' + (cfg.i18n.seconds || 'seconds')) +
                metaItem(cfg.i18n.resolution || 'Resolution', meta.width + ' × ' + meta.height) +
                metaItem(cfg.i18n.fps || 'FPS', String(meta.fps)) +
                metaItem(cfg.i18n.frames || 'Frames', String(meta.frame_count)) +
                '</ul>';

            resultEl.classList.remove('videocore-upload__result--hidden');
        }

        function metaItem(label, value) {
            return '<li><span class="videocore-upload__meta-label">' + escapeHtml(label) +
                '</span><span class="videocore-upload__meta-value">' + escapeHtml(String(value)) + '</span></li>';
        }

        function showError(msg) {
            progressWrap.classList.add('videocore-upload__progress--hidden');
            if (errorEl) {
                errorEl.textContent = msg;
                errorEl.classList.remove('videocore-upload__error--hidden');
            }
            setSubmitEnabled(!!selectedFile);
        }

        function finishWithError(msg) {
            setProgress(0, '');
            showError(msg);
        }

        function hideMessages() {
            if (resultEl) {
                resultEl.classList.add('videocore-upload__result--hidden');
            }
            if (errorEl) {
                errorEl.classList.add('videocore-upload__error--hidden');
            }
        }

        function escapeHtml(str) {
            var div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
