/* لقطة — سلوك الصفحات */

(function () {
  'use strict';

  /* ---------- صفحة الرفع ---------- */
  var form = document.getElementById('upload-form');
  if (form) {
    var input = document.getElementById('file-input');
    var dropzone = document.getElementById('dropzone');
    var chosen = document.getElementById('file-chosen');
    var nameEl = document.getElementById('file-name');
    var sizeEl = document.getElementById('file-size');
    var pickBtn = document.getElementById('pick-btn');
    var clearBtn = document.getElementById('clear-btn');
    var submitBtn = document.getElementById('submit-btn');
    var errorBox = document.getElementById('form-error');
    var progressWrap = document.getElementById('progress-wrap');
    var progressBar = document.getElementById('progress-bar');
    var progressLabel = document.getElementById('progress-label');
    var maxBytes = parseInt(form.getAttribute('data-max-bytes') || '0', 10);

    function human(bytes) {
      if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1).replace(/\.0$/, '') + ' ميجا';
      if (bytes >= 1024) return Math.round(bytes / 1024) + ' ك.ب';
      return bytes + ' بايت';
    }

    function showError(msg) {
      errorBox.textContent = msg;
      errorBox.hidden = false;
    }

    function clearError() {
      errorBox.hidden = true;
      errorBox.textContent = '';
    }

    function setFile(file) {
      if (!file) return;
      if (maxBytes && file.size > maxBytes) {
        showError('الملف أكبر من الحد (' + human(maxBytes) + '). اختار ملف أصغر.');
        input.value = '';
        return;
      }
      clearError();
      nameEl.textContent = file.name;
      sizeEl.textContent = human(file.size);
      chosen.hidden = false;
      dropzone.classList.add('has-file');
      submitBtn.disabled = false;
    }

    if (pickBtn) {
      pickBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        input.click();
      });
    }

    input.addEventListener('change', function () {
      if (input.files && input.files[0]) setFile(input.files[0]);
    });

    dropzone.addEventListener('click', function (e) {
      if (e.target === dropzone || e.target.classList.contains('dropzone-inner') ||
          e.target.classList.contains('drop-title') || e.target.classList.contains('drop-sub') ||
          e.target.classList.contains('drop-icon')) {
        input.click();
      }
    });

    ['dragenter', 'dragover'].forEach(function (evt) {
      dropzone.addEventListener(evt, function (e) {
        e.preventDefault();
        dropzone.classList.add('dragging');
      });
    });

    ['dragleave', 'drop'].forEach(function (evt) {
      dropzone.addEventListener(evt, function (e) {
        e.preventDefault();
        dropzone.classList.remove('dragging');
      });
    });

    dropzone.addEventListener('drop', function (e) {
      var files = e.dataTransfer && e.dataTransfer.files;
      if (files && files[0]) {
        input.files = files;
        setFile(files[0]);
      }
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        input.value = '';
        chosen.hidden = true;
        dropzone.classList.remove('has-file');
        submitBtn.disabled = true;
        clearError();
      });
    }

    form.addEventListener('submit', function (e) {
      if (!input.files || !input.files[0]) {
        e.preventDefault();
        showError('اختار فيديو الأول.');
        return;
      }
      e.preventDefault();
      clearError();
      submitBtn.disabled = true;
      progressWrap.hidden = false;

      var data = new FormData();
      data.append('video', input.files[0]);

      var xhr = new XMLHttpRequest();
      xhr.open('POST', form.getAttribute('action'), true);
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.setRequestHeader('Accept', 'application/json');

      xhr.upload.addEventListener('progress', function (ev) {
        if (ev.lengthComputable) {
          var pct = Math.round((ev.loaded / ev.total) * 100);
          progressBar.style.width = pct + '%';
          progressLabel.textContent = pct < 100 ? 'بنرفع الفيديو… ' + pct + '%' : 'بنستلم الملف…';
        }
      });

      xhr.addEventListener('load', function () {
        var res = null;
        try { res = JSON.parse(xhr.responseText); } catch (err) { res = null; }
        if (xhr.status >= 200 && xhr.status < 300 && res && res.url) {
          progressBar.style.width = '100%';
          progressLabel.textContent = 'بنبدأ التجهيز…';
          window.location.href = res.url;
          return;
        }
        submitBtn.disabled = false;
        progressWrap.hidden = true;
        progressBar.style.width = '0%';
        showError((res && res.error) ? res.error : 'الرفع فشل. جرب تاني.');
      });

      xhr.addEventListener('error', function () {
        submitBtn.disabled = false;
        progressWrap.hidden = true;
        showError('النت اتقطع أثناء الرفع. جرب تاني.');
      });

      xhr.send(data);
    });
  }

  /* ---------- صفحة الانتظار ---------- */
  var jobCard = document.getElementById('job-card');
  if (jobCard) {
    var statusUrl = jobCard.getAttribute('data-status-url');
    var resultUrl = jobCard.getAttribute('data-result-url');
    var bar = document.getElementById('job-bar');
    var percentEl = document.getElementById('job-percent');
    var messageEl = document.getElementById('job-message');
    var stageEls = document.querySelectorAll('#stages li');
    var order = ['download', 'analyze', 'cut', 'sticker', 'clip', 'square', 'voice'];
    var failures = 0;

    function paint(state) {
      var pct = Math.max(2, Math.min(100, state.progress || 0));
      bar.style.width = pct + '%';
      percentEl.textContent = pct;
      if (state.message) messageEl.textContent = state.message;

      var idx = order.indexOf(state.stage);
      stageEls.forEach(function (el) {
        var i = order.indexOf(el.getAttribute('data-stage'));
        el.classList.remove('done', 'active');
        if (idx >= 0 && i < idx) el.classList.add('done');
        if (idx >= 0 && i === idx) el.classList.add('active');
      });
    }

    function poll() {
      fetch(statusUrl, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (state) {
          failures = 0;
          if (state.status === 'done') {
            window.location.href = resultUrl;
            return;
          }
          if (state.status === 'failed') {
            messageEl.textContent = state.error || 'حصلت مشكلة.';
            document.querySelector('.spinner').style.display = 'none';
            return;
          }
          paint(state);
          setTimeout(poll, 1200);
        })
        .catch(function () {
          failures++;
          setTimeout(poll, failures > 5 ? 4000 : 1500);
        });
    }

    setTimeout(poll, 800);
  }

  /* ---------- نسخ اللينك ---------- */
  var copyBtn = document.getElementById('copy-btn');
  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      var field = document.getElementById('job-link');
      field.select();
      field.setSelectionRange(0, 99999);
      try {
        navigator.clipboard.writeText(field.value);
      } catch (err) {
        document.execCommand('copy');
      }
      copyBtn.textContent = 'اتنسخ ✓';
      setTimeout(function () { copyBtn.textContent = 'نسخ'; }, 1600);
    });
  }
})();
