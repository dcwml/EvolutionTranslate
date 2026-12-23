/* EvolutionTranslate v1.5.3 — VI 2.0 Admin Console Controller (Zero external deps) */
(function () {
  'use strict';

  var cfg = window.EVOT_ADMIN || {};
  var state = {
    pages: [],
    curPostId: parseInt(cfg.initPostId, 10) || 0,
    curLang: (cfg.targetLangs && cfg.targetLangs[0]) ? cfg.targetLangs[0] : 'es',
    subTab: 'segments',
    inspector: null,
    feOpen: false,
    feLang: cfg.sourceLang || 'en'
  };

  function toast(msg) {
    var el = document.getElementById('evotToast');
    if (!el) return;
    el.textContent = msg;
    el.classList.add('is-on');
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { el.classList.remove('is-on'); }, 2600);
  }

  function api(path, method, body) {
    var opts = {
      method: method || 'GET',
      headers: {
        'X-WP-Nonce': cfg.nonce || '',
        'Content-Type': 'application/json'
      },
      credentials: 'same-origin'
    };
    if (body) opts.body = JSON.stringify(body);
    return fetch((cfg.restUrl || '') + path, opts).then(function (r) { return r.json(); });
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  /* --------------------------------------------------------------------------
     1. modern-web-guidance `tabs` (Apple Segmented Pill Track + hidden="until-found")
     -------------------------------------------------------------------------- */
  function activateTab(tabKey, focusBtn) {
    var tabs = document.querySelectorAll('.evos-tab');
    for (var i = 0; i < tabs.length; i++) {
      var t = tabs[i];
      var match = t.getAttribute('data-tab') === tabKey;
      t.setAttribute('aria-selected', match ? 'true' : 'false');
      t.setAttribute('tabindex', match ? '0' : '-1');
      if (match) {
        t.setAttribute('focusgroupstart', '');
        if (focusBtn) t.focus();
      } else {
        t.removeAttribute('focusgroupstart');
      }
      var panelId = t.getAttribute('aria-controls');
      var panel = panelId ? document.getElementById(panelId) : null;
      if (panel) {
        if (match) panel.removeAttribute('hidden');
        else panel.setAttribute('hidden', 'until-found');
      }
    }
    try {
      var u = new URL(window.location.href);
      u.searchParams.set('tab', tabKey);
      window.history.replaceState({}, '', u.toString());
    } catch (e) {}

    if (tabKey === 'studio' && !state.pages.length) {
      loadStudioPages('');
    }
  }

  function initTabs() {
    var tablist = document.querySelector('.evos-tablist');
    if (!tablist) return;

    tablist.addEventListener('click', function (e) {
      var btn = e.target.closest('.evos-tab');
      if (btn) activateTab(btn.getAttribute('data-tab'), false);
    });

    tablist.addEventListener('keydown', function (e) {
      var tabs = Array.prototype.slice.call(tablist.querySelectorAll('.evos-tab'));
      var idx = tabs.indexOf(document.activeElement);
      if (idx < 0) return;
      var next = -1;
      if (e.key === 'ArrowRight') next = (idx + 1) % tabs.length;
      else if (e.key === 'ArrowLeft') next = (idx - 1 + tabs.length) % tabs.length;
      else if (e.key === 'Home') next = 0;
      else if (e.key === 'End') next = tabs.length - 1;
      if (next >= 0) {
        e.preventDefault();
        activateTab(tabs[next].getAttribute('data-tab'), true);
      }
    });

    // Sync browser Ctrl+F `beforematch` reveal on `hidden="until-found"` panels.
    var panels = document.querySelectorAll('.evos-tabpanel');
    for (var i = 0; i < panels.length; i++) {
      (function (panel) {
        panel.addEventListener('beforematch', function () {
          var id = panel.id.replace('evot-panel-', '');
          activateTab(id, false);
        });
      })(panels[i]);
    }

    if (cfg.initTab === 'studio') loadStudioPages('');
  }

  /* --------------------------------------------------------------------------
     2. P07=V3 Three-Column Translation & Media/PDF Override Studio
     -------------------------------------------------------------------------- */
  function loadStudioPages(query) {
    var listEl = document.getElementById('evotStudioPageList');
    if (!listEl) return;
    api('/pages?limit=50&search=' + encodeURIComponent(query || '')).then(function (res) {
      if (!res || !res.ok) {
        listEl.innerHTML = '<div class="evos-muted">加载页面失败</div>';
        return;
      }
      state.pages = res.items || [];
      renderStudioPageList();
      if (!state.curPostId && state.pages.length) {
        selectStudioPost(state.pages[0].post_id);
      } else if (state.curPostId) {
        loadInspector(state.curPostId, state.curLang);
      }
    });
  }

  function renderStudioPageList() {
    var listEl = document.getElementById('evotStudioPageList');
    if (!listEl) return;
    if (!state.pages.length) {
      listEl.innerHTML = '<div class="evos-muted" style="padding:10px 4px;">暂无已发布页面或文章</div>';
      return;
    }
    listEl.innerHTML = state.pages.map(function (p) {
      var lObj = (p.languages && p.languages[state.curLang]) ? p.languages[state.curLang] : { coverage_pct: 0, indexable: false };
      var act = p.post_id === state.curPostId ? ' is-active' : '';
      var dotCls = lObj.indexable ? 'evos-dot--ok' : 'evos-dot--warn';
      var pctText = (lObj.coverage_pct === null || typeof lObj.coverage_pct === 'undefined') ? '--' : (esc(lObj.coverage_pct) + '%');
      return '<div class="evos-pg-item' + act + '" data-pick-post="' + p.post_id + '">'
        + '<div style="font-weight:600;font-size:12.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(p.title) + '</div>'
        + '<div class="evos-flex-between evos-mt-6">'
        + '<span class="evos-mono evos-muted" style="font-size:11px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(p.path || '/') + '</span>'
        + '<span class="evos-chip evos-chip--xs"><span class="evos-dot ' + dotCls + '"></span>' + pctText + '</span>'
        + '</div></div>';
    }).join('');
  }

  function selectStudioPost(postId) {
    state.curPostId = postId;
    renderStudioPageList();
    loadInspector(postId, state.curLang);
  }

  function loadInspector(postId, lang) {
    var bodyEl = document.getElementById('evotStudioEditorBody');
    var saveBtn = document.getElementById('evotBtnSaveStudio');
    var retrBtn = document.getElementById('evotBtnRetranslatePage');
    if (!bodyEl) return;
    bodyEl.innerHTML = '<div class="evos-empty">正在提取整页语义结构与 &lt;b1&gt;/&lt;a1&gt; 块级占位符...</div>';
    if (saveBtn) saveBtn.disabled = true;
    if (retrBtn) retrBtn.disabled = true;

    api('/inspector?post_id=' + postId + '&lang=' + encodeURIComponent(lang)).then(function (res) {
      if (!res || !res.ok) {
        bodyEl.innerHTML = '<div class="evos-empty">提取失败，请检查站点回环访问。</div>';
        return;
      }
      state.inspector = res;
      if (saveBtn) saveBtn.disabled = false;
      if (retrBtn) retrBtn.disabled = false;
      renderInspectorView();
    }).catch(function () {
      bodyEl.innerHTML = '<div class="evos-empty">提取请求超时或网络异常，请重试。</div>';
    });
  }

  function renderInspectorView() {
    var ins = state.inspector;
    if (!ins) return;
    var titleEl = document.getElementById('evotStudioCurTitle');
    var urlEl = document.getElementById('evotStudioCurUrl');
    var gateEl = document.getElementById('evotStudioGateChip');
    var skuEl = document.getElementById('evotStudioSkuCloud');
    var prevLnk = document.getElementById('evotStudioPreviewLink');
    var bodyEl = document.getElementById('evotStudioEditorBody');

    if (titleEl) titleEl.textContent = '② ' + ins.lang.toUpperCase() + ' 整页双语精校';
    if (urlEl) urlEl.textContent = ins.target_url || '';
    if (prevLnk && ins.target_url) prevLnk.href = ins.target_url;

    var st = ins.lang_status || { coverage_pct: null, stored_coverage_pct: 0, indexable: false };
    var fetchFailed = (ins.fetch_ok === false);
    var covDisplay = (st.coverage_pct === null || typeof st.coverage_pct === 'undefined')
      ? (esc(st.stored_coverage_pct || 0) + '%（待重扫）')
      : (esc(st.coverage_pct) + '%');
    if (gateEl) {
      if (fetchFailed) {
        gateEl.innerHTML = '<span class="evos-chip"><span class="evos-dot evos-dot--err"></span>抓取受限 · 沿用已存 '
          + esc(st.stored_coverage_pct || 0) + '% · ' + (st.indexable ? '已放行' : '门禁保护') + '</span>';
      } else {
        gateEl.innerHTML = '<span class="evos-chip"><span class="evos-dot ' + (st.indexable ? 'evos-dot--ok' : 'evos-dot--warn') + '"></span>'
          + covDisplay + ' · ' + (st.indexable ? '已达标开放 Sitemap' : '门禁保护 noindex') + '</span>';
      }
    }
    if (skuEl) {
      var hits = ins.glossary_hit || [];
      skuEl.innerHTML = hits.length
        ? hits.map(function (h) { return '<span class="evos-chip evos-chip--xs evos-mono">' + esc(h) + '</span>'; }).join('')
        : '<span class="evos-muted" style="font-size:12px;">本页无特殊型号锁</span>';
    }

    if (state.subTab === 'media') {
      var media = ins.media || [];
      if (!media.length) {
        bodyEl.innerHTML = '<div class="evos-empty">本页未检测到可替换的图片或 .pdf 附件下载链接。</div>';
        return;
      }
      bodyEl.innerHTML = media.map(function (m, idx) {
        return '<div class="evos-seg-card">'
          + '<div class="evos-flex-between"><strong style="font-size:12.5px;">[' + esc(m.media_type.toUpperCase()) + '] ' + esc(m.label) + '</strong><span class="evos-muted" style="font-size:11px;">留空即共享原文件</span></div>'
          + '<div class="evos-mono evos-muted" style="font-size:11px;margin:4px 0;">原文件：' + esc(m.source_url) + '</div>'
          + '<input type="url" class="evos-input evos-mono" data-media-idx="' + idx + '" placeholder="粘贴 ' + esc(ins.lang.toUpperCase()) + ' 专属替换文件 URL..." value="' + esc(m.target_url) + '" />'
          + '</div>';
      }).join('');
      return;
    }

    var rows = ins.rows || [];
    var fetchBanner = fetchFailed
      ? '<div style="margin-bottom:10px;padding:10px 12px;border:1px solid #FECDD3;background:#FFF1F2;border-radius:8px;font-size:12px;color:#9F1239;">'
        + '<strong>源页实时抓取未完整成功</strong>（来源：<code>' + esc(ins.fetch_source || 'failed') + '</code>'
        + (ins.fetch_error ? (' · ' + esc(ins.fetch_error)) : '')
        + '）。已自动保留原覆盖率不被降级；Elementor 慢站可在「AI 接管 &amp; 自动队列」调高抓取超时或通过 <code>POST /recheck</code> 传入 HTML。</div>'
      : '';
    if (!rows.length) {
      bodyEl.innerHTML = fetchBanner + '<div class="evos-empty">' + (fetchFailed ? '因源页抓取失败，未能提取实时段落。' : '本页无可提取文本段落。') + '</div>';
      return;
    }

    bodyEl.innerHTML = fetchBanner + rows.map(function (r, idx) {
      var isTitle = r.ctx === 'title';
      var isMeta = r.ctx === 'meta_desc';
      var cap = isTitle ? 65 : (isMeta ? 158 : 0);
      var curLen = (r.translated || '').length;
      var badge = isTitle ? 'SEO Title (母语重构)' : (isMeta ? 'Meta Description' : (r.ctx === 'block' ? '整句块 (<b1>/<a1> 语序重排)' : r.ctx.toUpperCase()));
      var lockLbl = r.status >= 2 ? '已永久锁' : 'AI 译稿';

      return '<div class="evos-seg-card">'
        + '<div class="evos-flex-between" style="margin-bottom:5px;">'
        + '<span class="evos-chip evos-chip--xs evos-mono">' + esc(badge) + '</span>'
        + '<div style="display:flex;align-items:center;gap:8px;">'
        + (cap ? '<span class="evos-mono" id="evotCnt-' + idx + '" style="font-size:11px;color:' + (curLen <= cap ? 'var(--evos-dot-ok)' : 'var(--evos-dot-warn)') + ';">' + curLen + ' / ' + cap + '</span>' : '')
        + '<label style="font-size:11.5px;cursor:pointer;display:inline-flex;align-items:center;gap:4px;"><input type="checkbox" data-lock-idx="' + idx + '" ' + (r.status >= 2 ? 'checked' : '') + ' /> ' + lockLbl + '</label>'
        + '</div></div>'
        + '<div style="font-size:12px;color:var(--evos-ink-muted);margin-bottom:6px;word-break:break-word;">EN: ' + esc(r.source) + '</div>'
        + '<textarea rows="' + (isMeta || r.source.length > 90 ? 2 : 1) + '" class="evos-textarea" data-seg-idx="' + idx + '" data-cap="' + cap + '">' + esc(r.translated) + '</textarea>'
        + '</div>';
    }).join('');
  }

  function saveStudioCurrent() {
    var ins = state.inspector;
    if (!ins) return;
    var btn = document.getElementById('evotBtnSaveStudio');
    if (btn) btn.disabled = true;

    if (state.subTab === 'media') {
      var inputs = document.querySelectorAll('[data-media-idx]');
      var items = [];
      for (var i = 0; i < inputs.length; i++) {
        var idx = parseInt(inputs[i].getAttribute('data-media-idx'), 10);
        var row = ins.media[idx];
        if (row) {
          items.push({
            source_url: row.source_url,
            target_url: inputs[i].value.trim(),
            media_type: row.media_type
          });
        }
      }
      api('/media', 'POST', { lang: ins.lang, post_id: ins.post_id, items: items }).then(function (res) {
        if (btn) btn.disabled = false;
        if (res && res.ok) {
          toast('已保存媒体/PDF 替换并刷新页面缓存！');
          loadInspector(ins.post_id, ins.lang);
        } else {
          toast('保存失败');
        }
      }).catch(function () {
        if (btn) btn.disabled = false;
        toast('保存请求失败，请检查网络或刷新重试');
      });
      return;
    }

    var areas = document.querySelectorAll('[data-seg-idx]');
    var segs = [];
    for (var j = 0; j < areas.length; j++) {
      var sIdx = parseInt(areas[j].getAttribute('data-seg-idx'), 10);
      var r = ins.rows[sIdx];
      var lockChk = document.querySelector('[data-lock-idx="' + sIdx + '"]');
      var val = areas[j].value.trim();
      if (r && val !== '') {
        segs.push({
          seg_hash: r.seg_hash,
          ctx: r.ctx,
          source: r.source,
          translated: val,
          status: (lockChk && lockChk.checked) ? 2 : 1
        });
      }
    }

    api('/push', 'POST', { lang: ins.lang, post_id: ins.post_id, status: 2, force_overwrite: true, segments: segs }).then(function (res) {
      if (btn) btn.disabled = false;
      if (res && res.ok) {
        toast('已保存 ' + res.total_saved + ' 段译文、重算 95% 门禁并刷新缓存！');
        loadStudioPages(document.getElementById('evotStudioSearch') ? document.getElementById('evotStudioSearch').value : '');
      } else {
        toast('保存失败');
      }
    }).catch(function () {
      if (btn) btn.disabled = false;
      toast('保存请求超时或失败，请检查网络后重试');
    });
  }

  function initStudioEvents() {
    var listEl = document.getElementById('evotStudioPageList');
    if (listEl) {
      listEl.addEventListener('click', function (e) {
        var card = e.target.closest('[data-pick-post]');
        if (card) selectStudioPost(parseInt(card.getAttribute('data-pick-post'), 10));
      });
    }

    var pills = document.getElementById('evotStudioLangPills');
    if (pills) {
      pills.addEventListener('click', function (e) {
        var b = e.target.closest('[data-studio-lang]');
        if (!b) return;
        state.curLang = b.getAttribute('data-studio-lang');
        var all = pills.querySelectorAll('.evos-lang-pill');
        for (var i = 0; i < all.length; i++) all[i].classList.toggle('is-active', all[i] === b);
        renderStudioPageList();
        if (state.curPostId) loadInspector(state.curPostId, state.curLang);
      });
    }

    document.querySelectorAll('[data-studio-sub]').forEach(function (b) {
      b.addEventListener('click', function () {
        state.subTab = b.getAttribute('data-studio-sub');
        document.querySelectorAll('[data-studio-sub]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
        renderInspectorView();
      });
    });

    var editorBody = document.getElementById('evotStudioEditorBody');
    var retrBtn = document.getElementById('evotBtnRetranslatePage');
    if (retrBtn) {
      retrBtn.addEventListener('click', function () {
        if (!state.curPostId) return;
        retrBtn.disabled = true;
        toast('正在调用 AI 按当前风格与术语表重翻本页（已保护人工锁定译文）...');
        api('/queue/retranslate', 'POST', {
          post_id: state.curPostId,
          lang: state.curLang,
          include_locked: false,
          run_now: true
        }).then(function (res) {
          retrBtn.disabled = false;
          toast((res && res.message) ? res.message : '重翻请求已执行');
          if (res && res.ok) {
            loadStudioPages(document.getElementById('evotStudioSearch') ? document.getElementById('evotStudioSearch').value : '');
          }
        }).catch(function () {
          retrBtn.disabled = false;
          toast('重翻请求超时或失败，请检查 API 连通性。');
        });
      });
    }
    if (editorBody) {
      editorBody.addEventListener('input', function (e) {
        var ta = e.target;
        if (!ta || !ta.hasAttribute('data-seg-idx')) return;
        var cap = parseInt(ta.getAttribute('data-cap'), 10) || 0;
        if (cap > 0) {
          var idx = ta.getAttribute('data-seg-idx');
          var cntEl = document.getElementById('evotCnt-' + idx);
          if (cntEl) {
            cntEl.textContent = ta.value.length + ' / ' + cap;
            cntEl.style.color = ta.value.length <= cap ? 'var(--evos-dot-ok)' : 'var(--evos-dot-warn)';
          }
        }
      });
    }

    var searchIn = document.getElementById('evotStudioSearch');
    if (searchIn) {
      var timer = null;
      searchIn.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { loadStudioPages(searchIn.value); }, 260);
      });
    }

    var saveBtn = document.getElementById('evotBtnSaveStudio');
    if (saveBtn) saveBtn.addEventListener('click', saveStudioCurrent);

    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        var studioPanel = document.getElementById('evot-panel-studio');
        if (studioPanel && !studioPanel.hasAttribute('hidden') && state.inspector) {
          e.preventDefault();
          saveStudioCurrent();
        }
      }
    });
  }

  /* --------------------------------------------------------------------------
     3. Tab 3 Live Frontend Switcher Preview Sandbox
     -------------------------------------------------------------------------- */
  function renderFePreview() {
    var mount = document.getElementById('evotFePreviewMount');
    var box = document.getElementById('evotFePreviewBox');
    var presetEl = document.getElementById('evotSwPreset');
    var labelEl = document.getElementById('evotSwLabel');
    var radEl = document.getElementById('evotSwRadius');
    var radValEl = document.getElementById('evotSwRadiusVal');
    var flagEl = document.getElementById('evotSwFlags');
    if (!mount || !presetEl) return;

    var preset = presetEl.value || 'v1';
    var lMode = labelEl ? labelEl.value : 'code';
    var rad = radEl ? (parseInt(radEl.value, 10) || 0) : 0;
    var showFlag = flagEl ? flagEl.checked : true;
    if (radValEl) radValEl.textContent = rad + 'px';
    if (box) box.classList.toggle('is-dark', preset === 'v3');

    var codes = [cfg.sourceLang || 'en'].concat(cfg.targetLangs || ['fr', 'es', 'ru', 'ar', 'pt']).slice(0, 6);
    var fmt = function (c) {
      var m = (cfg.catalog && cfg.catalog[c]) ? cfg.catalog[c] : { upper: c.toUpperCase(), native: c };
      if (lMode === 'native') return m.native;
      if (lMode === 'both') return m.upper + ' · ' + m.native;
      return m.upper;
    };
    var flag = function (c) { return (showFlag && cfg.flags && cfg.flags[c]) ? cfg.flags[c] : ''; };

    if (preset === 'v2') {
      mount.innerHTML = '<div style="display:inline-flex;gap:6px;padding:6px 10px;border:1px solid #E4E4E7;background:#FFF;color:#09090B;border-radius:' + rad + 'px;">'
        + codes.map(function (c) {
          return '<span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:' + (c === state.feLang ? '700' : '500') + ';cursor:pointer;" data-fe-pick="' + c + '">' + flag(c) + esc(fmt(c)) + '</span>';
        }).join('<span style="opacity:.3">/</span>') + '</div>';
      renderMobilePreview();
      return;
    }

    if (preset === 'v5') {
      mount.innerHTML = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;min-width:250px;">'
        + codes.map(function (c) {
          return '<div data-fe-pick="' + c + '" style="display:flex;align-items:center;gap:7px;padding:7px 10px;border:1px solid ' + (c === state.feLang ? '#09090B' : '#E4E4E7') + ';background:#FFF;color:#09090B;border-radius:' + rad + 'px;font-size:12px;font-weight:700;cursor:pointer;">' + flag(c) + esc(fmt(c)) + '</div>';
        }).join('') + '</div>';
      renderMobilePreview();
      return;
    }

    var effRad = (preset === 'v4' && rad === 0) ? 999 : rad;
    var isDark = preset === 'v3';
    var btnBg = isDark ? 'rgba(255,255,255,.12)' : '#FFFFFF';
    var btnFg = isDark ? '#FFFFFF' : '#000000';
    var btnBd = isDark ? 'rgba(255,255,255,.3)' : '#E2E5EA';

    mount.innerHTML = '<div style="position:relative;display:inline-block;">'
      + '<button type="button" id="evotFeTrig" style="appearance:none;display:inline-flex;align-items:center;justify-content:space-between;gap:9px;min-width:114px;height:40px;padding:0 13px;background:' + btnBg + ';color:' + btnFg + ';border:1px solid ' + btnBd + ';border-radius:' + effRad + 'px;font-size:13px;font-weight:700;cursor:pointer;">'
      + '<span style="display:inline-flex;align-items:center;gap:8px;">' + flag(state.feLang) + '<span>' + esc(fmt(state.feLang)) + '</span></span>'
      + '<span>' + (state.feOpen ? '▴' : '▾') + '</span></button>'
      + (state.feOpen ? '<div style="position:absolute;top:calc(100% + 2px);left:0;min-width:100%;background:' + (isDark ? '#09090B' : '#FFF') + ';color:' + btnFg + ';border:1px solid ' + btnBd + ';border-top:2px solid ' + btnFg + ';border-radius:' + Math.min(12, effRad) + 'px;padding:4px 0;z-index:30;box-shadow:0 12px 26px rgba(9,9,11,.12);">'
        + codes.filter(function (c) { return c !== state.feLang; }).map(function (c) {
          return '<div data-fe-pick="' + c + '" style="display:flex;align-items:center;gap:9px;padding:7px 13px;font-size:12.5px;font-weight:700;cursor:pointer;">' + flag(c) + '<span>' + esc(fmt(c)) + '</span></div>';
        }).join('') + '</div>' : '')
      + '</div>';
    renderMobilePreview();
  }

  function renderMobilePreview() {
    var headSlot = document.getElementById('evotPhoneHeadMount');
    var blSlot = document.getElementById('evotPhoneBlMount');
    var brSlot = document.getElementById('evotPhoneBrMount');
    var group = document.getElementById('evotMbModeGroup');
    if (!headSlot || !blSlot || !brSlot || !group) return;

    var checked = group.querySelector('input[type="radio"]:checked');
    var mode = checked ? checked.value : 'none';
    var cards = group.querySelectorAll('.evos-mb-card');
    for (var i = 0; i < cards.length; i++) {
      var r = cards[i].querySelector('input[type="radio"]');
      cards[i].classList.toggle('is-selected', !!(r && r.checked));
    }

    var presetEl = document.getElementById('evotSwPreset');
    var labelEl = document.getElementById('evotSwLabel');
    var radEl = document.getElementById('evotSwRadius');
    var flagEl = document.getElementById('evotSwFlags');
    var offEl = document.getElementById('evotMbOffset');

    var preset = presetEl ? presetEl.value : 'v1';
    var lMode = labelEl ? labelEl.value : 'code';
    var rad = radEl ? (parseInt(radEl.value, 10) || 0) : 0;
    var showFlag = flagEl ? flagEl.checked : true;
    var offset = offEl ? Math.max(8, Math.min(48, Math.round((parseInt(offEl.value, 10) || 18) * 0.55))) : 10;

    var m = (cfg.catalog && cfg.catalog[state.feLang]) ? cfg.catalog[state.feLang] : { upper: state.feLang.toUpperCase(), native: state.feLang };
    var lbl = lMode === 'native' ? m.native : (lMode === 'both' ? m.upper : m.upper);
    var fl = (showFlag && cfg.flags && cfg.flags[state.feLang]) ? cfg.flags[state.feLang] : '';
    var effRad = (preset === 'v4' && rad === 0 && mode !== 'header') ? 999 : rad;
    var isDark = preset === 'v3';
    var bg = isDark ? '#09090B' : '#FFFFFF';
    var fg = isDark ? '#FFFFFF' : '#09090B';
    var bd = isDark ? '#27272A' : '#D4D4D8';

    var chipHtml = '<span style="display:inline-flex;align-items:center;gap:4px;height:24px;padding:0 7px;background:' + bg + ';color:' + fg + ';border:1px solid ' + bd + ';border-radius:' + effRad + 'px;font-size:10px;font-weight:700;box-shadow:' + (mode === 'header' ? 'none' : '0 4px 12px rgba(9,9,11,.14)') + ';">'
      + (fl ? '<span style="display:inline-flex;transform:scale(.75);transform-origin:left center;">' + fl + '</span>' : '')
      + '<span>' + esc(lbl) + '</span><span style="font-size:8px;">▾</span></span>';

    headSlot.innerHTML = mode === 'header' ? chipHtml : '';
    blSlot.innerHTML = mode === 'bottom-left' ? chipHtml : '';
    brSlot.innerHTML = mode === 'bottom-right' ? chipHtml : '';
    blSlot.style.bottom = offset + 'px';
    brSlot.style.bottom = offset + 'px';
  }

  function initFePreview() {
    var mount = document.getElementById('evotFePreviewMount');
    if (!mount) return;
    ['evotSwPreset', 'evotSwLabel', 'evotSwRadius', 'evotSwFlags', 'evotMbBp', 'evotMbOffset'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) {
        el.addEventListener('input', renderFePreview);
        el.addEventListener('change', renderFePreview);
      }
    });
    var mbGroup = document.getElementById('evotMbModeGroup');
    if (mbGroup) {
      mbGroup.addEventListener('change', renderMobilePreview);
    }
    mount.addEventListener('click', function (e) {
      if (e.target.closest('#evotFeTrig')) {
        state.feOpen = !state.feOpen;
        renderFePreview();
        return;
      }
      var pick = e.target.closest('[data-fe-pick]');
      if (pick) {
        state.feLang = pick.getAttribute('data-fe-pick');
        state.feOpen = false;
        renderFePreview();
      }
    });
    renderFePreview();
  }

  /* --------------------------------------------------------------------------
     4. Global Masthead & Takeover Actions
     -------------------------------------------------------------------------- */
  function initActions() {
    var btnScan = document.getElementById('evotBtnScanCompile');
    if (btnScan) {
      btnScan.addEventListener('click', function () {
        btnScan.disabled = true;
        toast('正在扫描全站覆盖率并重编译 O(1) PHP 快照...');
        api('/snapshots/compile', 'POST', { scan: 1 }).then(function (res) {
          btnScan.disabled = false;
          if (res && res.ok) {
            toast('已扫描 ' + res.scanned + ' 页并刷新全部编译快照！');
            setTimeout(function () { window.location.reload(); }, 900);
          } else {
            toast('扫描或编译失败');
          }
        }).catch(function () {
          btnScan.disabled = false;
          toast('扫描编译请求超时或失败，请稍后重试');
        });
      });
    }

    var btnRunQ = document.getElementById('evotBtnRunQueue');
    if (btnRunQ) {
      btnRunQ.addEventListener('click', function () {
        btnRunQ.disabled = true;
        api('/queue/run', 'POST', {}).then(function (res) {
          btnRunQ.disabled = false;
          var badge = document.getElementById('evotQueueBadge');
          if (badge && res && typeof res.remaining_jobs === 'number') {
            badge.textContent = String(res.remaining_jobs);
          }
          toast((res && res.message) ? res.message : '队列执行完毕');
        }).catch(function () {
          btnRunQ.disabled = false;
          toast('队列推进请求超时或网络中断，请稍后重试');
        });
      });
    }

    function copyText(text, okMsg) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () {
          toast(okMsg);
        }).catch(function () {
          fallbackCopy(text, okMsg);
        });
        return;
      }
      fallbackCopy(text, okMsg);
    }

    function fallbackCopy(text, okMsg) {
      try {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var copied = document.execCommand('copy');
        document.body.removeChild(ta);
        toast(copied ? okMsg : '浏览器限制剪贴板访问，请手动选中复制');
      } catch (e) {
        toast('浏览器限制剪贴板访问，请手动选中复制');
      }
    }

    var btnCopy = document.getElementById('evotBtnCopyPrompt');
    if (btnCopy) {
      btnCopy.addEventListener('click', function () {
        var pre = document.getElementById('evotTakeoverPrompt');
        if (pre) {
          copyText(pre.textContent || '', '已复制 AI 接管与定时巡检指令！');
        }
      });
    }

    var btnCopyInc = document.getElementById('evotBtnCopyIncremental');
    if (btnCopyInc) {
      btnCopyInc.addEventListener('click', function () {
        var txt = btnCopyInc.getAttribute('data-prompt') || '';
        if (txt) {
          copyText(txt, '已复制增量补翻指令！');
        }
      });
    }

    var btnTestNotify = document.getElementById('evotBtnTestNotify');
    if (btnTestNotify) {
      btnTestNotify.addEventListener('click', function () {
        btnTestNotify.disabled = true;
        var emailEl = document.getElementById('evotNotifyEmailInput');
        var emailVal = emailEl ? emailEl.value.trim() : '';
        toast('正在发送测试邮件验证站点发信通道...');
        api('/notify/test', 'POST', { email: emailVal }).then(function (res) {
          btnTestNotify.disabled = false;
          toast((res && res.message) ? res.message : '测试请求已完成');
        }).catch(function () {
          btnTestNotify.disabled = false;
          toast('测试邮件请求失败，请检查网络连接或浏览器控制台');
        });
      });
    }

    var btnRot = document.getElementById('evotBtnRotateKey');
    if (btnRot) {
      btnRot.addEventListener('click', function () {
        api('/settings', 'POST', { rotate_api_key: 1 }).then(function (res) {
          if (res && res.ok && res.api_key) {
            toast('已轮换新密钥，页面即将刷新');
            setTimeout(function () { window.location.reload(); }, 800);
          }
        });
      });
    }

    var btnTrp = document.getElementById('evotBtnImportTrp');
    if (btnTrp) {
      btnTrp.addEventListener('click', function () {
        btnTrp.disabled = true;
        var inc = document.getElementById('evotTrpIncludeAuto');
        var mode = (inc && inc.checked) ? 'all' : 'human_only';
        api('/import-trp', 'POST', { mode: mode }).then(function (res) {
          btnTrp.disabled = false;
          if (res && res.ok) {
            toast('导入完成：提取人工精品 ' + res.imported_human + ' 条，拦截旧机翻垃圾 ' + res.discarded_slop + ' 条！');
          }
        });
      });
    }

    var btnArchScan = document.getElementById('evotBtnScanArchives');
    if (btnArchScan) {
      btnArchScan.addEventListener('click', function () {
        btnArchScan.disabled = true;
        var hint = document.getElementById('evotScanArchivesHint');
        if (hint) hint.textContent = '';
        toast('正在扫描并翻译归档页（分类 / 标签 / 自定义分类法 / CPT 归档）...');
        api('/archives/scan', 'POST', { budget: 45 }).then(function (res) {
          btnArchScan.disabled = false;
          if (res && res.ok) {
            toast(res.message || '归档扫描完成');
            if (hint) {
              hint.textContent = (res.remaining > 0)
                ? '本轮时间预算用尽，剩余 ' + res.remaining + ' 个归档待推进——再次点击继续，或改用「自动全部翻译」。'
                : '全部归档已推进完毕。';
            }
          } else {
            toast((res && res.message) ? res.message : '归档扫描失败，请稍后重试');
          }
        }).catch(function () {
          btnArchScan.disabled = false;
          toast('归档扫描请求失败，请检查网络连接或浏览器控制台');
        });
      });
    }

    // v1.5.3 unattended auto chain: start once on the server (WP-Cron keeps advancing), poll for progress.
    var btnArchAuto = document.getElementById('evotBtnAutoArchives');
    var btnArchAutoStop = document.getElementById('evotBtnAutoArchivesStop');
    var archAutoPolling = false;
    var archAutoTimer = null;
    var archAutoGen = 0;
    function archAutoSchedulePoll(delayMs) {
      if (archAutoTimer) {
        clearTimeout(archAutoTimer);
        archAutoTimer = null;
      }
      if (!archAutoPolling) return;
      archAutoTimer = setTimeout(archAutoPoll, delayMs);
    }
    function archAutoStopPolling(msg) {
      archAutoPolling = false;
      archAutoGen += 1;
      if (archAutoTimer) {
        clearTimeout(archAutoTimer);
        archAutoTimer = null;
      }
      if (btnArchAutoStop) btnArchAutoStop.hidden = true;
      if (btnArchAuto) btnArchAuto.disabled = false;
      var hint = document.getElementById('evotScanArchivesHint');
      if (hint && msg) hint.textContent = msg;
    }
    function archAutoPoll() {
      if (!archAutoPolling) return;
      var gen = archAutoGen;
      api('/archives', 'GET').then(function (res) {
        if (!archAutoPolling || gen !== archAutoGen) return;
        var auto = (res && res.auto) || null;
        var hint = document.getElementById('evotScanArchivesHint');
        if (!auto || auto.finished_at) {
          archAutoStopPolling((auto && auto.last_note) ? auto.last_note : '自动推进已结束。');
          toast((auto && auto.last_note) ? auto.last_note : '自动推进已结束');
          return;
        }
        var total = (res && res.items && res.items.length) || 0;
        var rem = (typeof res.remaining === 'number') ? res.remaining : 0;
        if (hint) hint.textContent = '自动推进中：第 ' + (auto.rounds || 0) + ' 轮 · 剩余 ' + rem + '/' + total + ' 个归档待达标（后台运行，可关闭本页）';
        archAutoSchedulePoll(12000);
      }).catch(function () {
        if (!archAutoPolling || gen !== archAutoGen) return;
        archAutoSchedulePoll(20000);
      });
    }
    if (btnArchAuto) {
      btnArchAuto.addEventListener('click', function () {
        btnArchAuto.disabled = true;
        var hint = document.getElementById('evotScanArchivesHint');
        if (hint) hint.textContent = '正在启动自动推进（第一轮立即执行）...';
        api('/archives/scan', 'POST', { auto: 1 }).then(function (res) {
          if (res && res.ok) {
            var legEnded = (res.leg && (res.leg.finished || res.leg.cancelled || res.leg.stopped))
              || (res.state && res.state.finished_at);
            if (legEnded) {
              archAutoStopPolling(res.message || '全部归档已推进完毕，自动推进结束。');
              toast(res.message || '全部归档已推进完毕');
              return;
            }
            if (btnArchAutoStop) btnArchAutoStop.hidden = false;
            archAutoPolling = true;
            archAutoGen += 1;
            toast(res.message || '自动推进已启动');
            if (hint) hint.textContent = res.message || '自动推进已启动';
            archAutoPoll();
          } else {
            btnArchAuto.disabled = false;
            toast((res && res.message) ? res.message : '自动推进启动失败');
            if (hint) hint.textContent = '';
          }
        }).catch(function () {
          btnArchAuto.disabled = false;
          toast('自动推进请求失败，请检查网络连接或浏览器控制台');
        });
      });
    }
    if (btnArchAutoStop) {
      btnArchAutoStop.addEventListener('click', function () {
        btnArchAutoStop.disabled = true;
        api('/archives/scan', 'POST', { cancel: 1 }).then(function (res) {
          btnArchAutoStop.disabled = false;
          archAutoStopPolling((res && res.message) ? res.message : '自动推进已停止。');
          toast((res && res.message) ? res.message : '自动推进已停止');
        }).catch(function () {
          btnArchAutoStop.disabled = false;
          toast('停止请求失败，请重试');
        });
      });
    }
    // v1.5.3: restore live background auto-chain progress & Stop button when reopening Tab 5 (only when PHP marks active run).
    if (btnArchAuto) {
      var initAutoActive = btnArchAuto.getAttribute('data-archive-auto-active') === '1';
      var initAutoNote = btnArchAuto.getAttribute('data-archive-last-note') || '';
      var initHint = document.getElementById('evotScanArchivesHint');
      if (initAutoActive) {
        btnArchAuto.disabled = true;
        if (btnArchAutoStop) btnArchAutoStop.hidden = false;
        archAutoPolling = true;
        archAutoGen += 1;
        var initGen = archAutoGen;
        api('/archives', 'GET').then(function (res) {
          if (!archAutoPolling || initGen !== archAutoGen) return;
          var auto = (res && res.auto) || null;
          if (!auto) {
            archAutoStopPolling('');
            return;
          }
          if (!auto.finished_at) {
            var total = (res && res.items && res.items.length) || 0;
            var rem = (typeof res.remaining === 'number') ? res.remaining : 0;
            if (initHint) initHint.textContent = '自动推进中：第 ' + (auto.rounds || 0) + ' 轮 · 剩余 ' + rem + '/' + total + ' 个归档待达标（后台运行，可关闭本页）';
            archAutoSchedulePoll(12000);
          } else {
            archAutoStopPolling(auto.last_note || '自动推进已结束。');
          }
        }).catch(function () {
          if (archAutoPolling && initGen === archAutoGen) archAutoSchedulePoll(20000);
        });
      } else if (initHint && initAutoNote && !initHint.textContent) {
        initHint.textContent = initAutoNote;
      }
    }

    var presetBox = document.getElementById('evotLlmPresets');
    var urlInputEl = document.getElementById('evotLlmUrlInput');
    if (presetBox) {
      presetBox.addEventListener('click', function (e) {
        var b = e.target.closest('[data-preset]');
        if (!b) return;
        var pVal = b.getAttribute('data-preset') || 'deepseek';
        var uVal = b.getAttribute('data-url') || '';
        var mVal = b.getAttribute('data-model') || '';
        var pIn = document.getElementById('evotLlmPresetInput');
        var mIn = document.getElementById('evotLlmModelInput');
        if (pIn) pIn.value = pVal;
        if (pVal === 'custom') {
          if (urlInputEl) {
            var curU = (urlInputEl.value || '').trim().toLowerCase();
            if (curU.indexOf('api.deepseek.com') !== -1 || curU.indexOf('api.openai.com') !== -1 || curU.indexOf('generativelanguage.googleapis.com') !== -1 || curU.indexOf('api.anthropic.com') !== -1) {
              urlInputEl.value = '';
            }
            urlInputEl.placeholder = 'https://your-openai-compatible-host/v1';
            urlInputEl.focus();
          }
          toast('已切换自定义 OpenAI 兼容接口，请填写 Base URL、模型名与对应 API Key 后保存');
          return;
        }
        if (urlInputEl) urlInputEl.value = uVal;
        if (mIn) mIn.value = mVal;
        toast('已切换预设：' + b.textContent + '（更换服务商需重填对应 API Key 并保存）');
      });
    }
    if (urlInputEl) {
      var officialHosts = {
        'api.deepseek.com': true,
        'api.openai.com': true,
        'generativelanguage.googleapis.com': true,
        'api.anthropic.com': true
      };
      var syncPresetFromUrl = function () {
        var pIn = document.getElementById('evotLlmPresetInput');
        if (!pIn) return;
        var raw = (urlInputEl.value || '').trim();
        if (!raw) return;
        var host = '';
        try {
          host = (new URL(raw)).hostname.toLowerCase();
        } catch (e) {
          host = '';
        }
        if (!host || !officialHosts[host]) {
          pIn.value = 'custom';
        }
      };
      urlInputEl.addEventListener('input', syncPresetFromUrl);
      urlInputEl.addEventListener('change', syncPresetFromUrl);
    }

    function collectLlmFormOverrides() {
      var ov = {};
      var pEl = document.getElementById('evotLlmPresetInput');
      var uEl = document.getElementById('evotLlmUrlInput');
      var mEl = document.getElementById('evotLlmModelInput');
      var kEl = document.getElementById('evotLlmApiKeyInput');
      var tEl = document.getElementById('evotLlmToneSelect');
      var eEl = document.getElementById('evotLlmEffortSelect');
      var cEl = document.getElementById('evotLlmCustomPrompt');
      if (pEl && pEl.value) ov.llm_preset = pEl.value.trim();
      if (uEl && uEl.value) ov.llm_base_url = uEl.value.trim();
      if (mEl && mEl.value) ov.llm_model = mEl.value.trim();
      if (kEl && kEl.value && kEl.value.indexOf('•') === -1 && kEl.value.indexOf('***') === -1) ov.llm_api_key = kEl.value.trim();
      if (tEl && tEl.value) ov.llm_tone = tEl.value;
      if (eEl && eEl.value) ov.llm_effort = eEl.value;
      if (cEl) ov.llm_custom_prompt = cEl.value.trim();
      return ov;
    }

    var btnTest = document.getElementById('evotBtnTestLlm');
    if (btnTest) {
      btnTest.addEventListener('click', function () {
        btnTest.disabled = true;
        toast('正在测试大模型 API 连通性...');
        api('/test-llm', 'POST', collectLlmFormOverrides()).then(function (res) {
          btnTest.disabled = false;
          toast((res && res.message) ? res.message : '测试结束');
        }).catch(function () {
          btnTest.disabled = false;
          toast('测试请求失败，请检查网络或服务商地址。');
        });
      });
    }

    var btnPreview = document.getElementById('evotBtnPreviewLlm');
    if (btnPreview) {
      btnPreview.addEventListener('click', function () {
        var langSel = document.getElementById('evotPreviewLang');
        var outBox = document.getElementById('evotLlmPreviewOut');
        var payload = collectLlmFormOverrides();
        payload.lang = langSel ? langSel.value : 'es';
        btnPreview.disabled = true;
        toast('正在调用真实 API 按当前风格试翻 4 段语义样本...');
        api('/llm/preview', 'POST', payload).then(function (res) {
          btnPreview.disabled = false;
          toast((res && res.message) ? res.message : '试翻完成');
          if (!outBox) return;
          outBox.style.display = 'block';
          if (!res || !res.ok || !res.rows) {
            outBox.innerHTML = '<div style="padding:10px;border:1px solid #FECDD3;background:#FFF1F2;border-radius:8px;font-size:12.5px;color:#9F1239;">' + esc((res && res.message) ? res.message : '试翻失败') + '</div>';
            return;
          }
          outBox.innerHTML = '<div style="border:1px solid var(--evos-border);border-radius:8px;overflow:hidden;font-size:12.5px;">'
            + '<div style="padding:7px 10px;background:var(--evos-page);border-bottom:1px solid var(--evos-border);font-weight:600;">' + esc(res.message) + '</div>'
            + res.rows.map(function (r) {
              var badge = r.valid
                ? '<span style="color:#0284C7;font-weight:600;">✓ 5维质检通过 (' + r.char_len + '字)</span>'
                : '<span style="color:#D97706;font-weight:600;">⚠ ' + esc((r.issues || []).join(', ')) + '</span>';
              return '<div style="padding:9px 10px;border-bottom:1px solid var(--evos-border);background:#FFF;">'
                + '<div style="display:flex;justify-content:space-between;gap:8px;margin-bottom:4px;"><code style="font-size:11px;text-transform:uppercase;">' + esc(r.ctx) + '</code>' + badge + '</div>'
                + '<div style="color:#71717A;margin-bottom:4px;">' + esc(r.source) + '</div>'
                + '<div style="color:#09090B;font-weight:500;">' + esc(r.translated || '(未返回)') + '</div>'
                + '</div>';
            }).join('')
            + '</div>';
        }).catch(function () {
          btnPreview.disabled = false;
          toast('试翻请求失败，请检查网络或 API Key。');
        });
      });
    }

    var loopRunning = false;
    var btnLoop = document.getElementById('evotBtnRunQueueLoop');
    if (btnLoop) {
      btnLoop.addEventListener('click', function () {
        var box = document.getElementById('evotBatchProgressBox');
        if (loopRunning) {
          loopRunning = false;
          btnLoop.textContent = '② 连续推进直到翻完';
          toast('已请求暂停，当前批次结束后停止。');
          return;
        }
        loopRunning = true;
        btnLoop.textContent = '暂停连续推进';
        var doneTotal = 0;
        var lockRetries = 0;
        var zeroStreak = 0;
        if (box) {
          box.style.display = 'block';
          box.textContent = '正在启动纯 API 连续全站翻译推进...';
        }
        function step() {
          if (!loopRunning) return;
          api('/queue/run', 'POST', {}).then(function (res) {
            if (!res || !res.ok) {
              if (res && res.locked && lockRetries < 5 && loopRunning) {
                lockRetries += 1;
                if (box) box.textContent = '后台 Cron 正在处理中，2.5 秒后自动继续推进（第 ' + lockRetries + '/5 次重试）...';
                setTimeout(step, 2500);
                return;
              }
              loopRunning = false;
              btnLoop.textContent = '② 连续推进直到翻完';
              var msg = (res && res.message) ? res.message : '推进中断，请检查 API 配置。';
              if (box) box.textContent = msg;
              toast(msg);
              return;
            }
            lockRetries = 0;
            var proc = res.processed || 0;
            doneTotal += proc;
            zeroStreak = proc > 0 ? 0 : (zeroStreak + 1);
            var remJobs = (typeof res.remaining_jobs === 'number') ? res.remaining_jobs : 0;
            var remPosts = (typeof res.remaining_posts === 'number') ? res.remaining_posts : 0;
            var exFailed = (typeof res.exhausted_failed === 'number') ? res.exhausted_failed : 0;
            var attempted = Array.isArray(res.details) ? res.details.length : 0;
            var badge = document.getElementById('evotQueueBadge');
            if (badge) badge.textContent = String(remJobs);
            if (box) {
              var line = '本轮完成 ' + proc + ' 项 · 累计完成 ' + doneTotal + ' 项 · 剩余待译 ' + remJobs + ' 项（' + remPosts + ' 篇）';
              if (exFailed > 0) line += ' · 永久失败待排查 ' + exFailed + ' 项';
              box.textContent = line;
            }
            if (!loopRunning) return;
            if (remJobs > 0 && attempted > 0 && zeroStreak < 3) {
              setTimeout(step, 400);
            } else {
              loopRunning = false;
              btnLoop.textContent = '② 连续推进直到翻完';
              if (remJobs === 0 && exFailed === 0) {
                toast('全站待译队列已全部翻译完成！');
              } else if (remJobs === 0 && exFailed > 0) {
                toast('可执行队列已清空（另有 ' + exFailed + ' 项多次失败任务需检查错误详情）');
              } else {
                toast('连续 3 项未成功，推进已暂停（剩余项请检查队列错误详情）');
              }
            }
          }).catch(function () {
            loopRunning = false;
            btnLoop.textContent = '② 连续推进直到翻完';
            if (box) box.textContent = '网络请求中断，可随时再次点击续跑（已翻页面自动跳过）。';
            toast('网络中断，可随时点续跑。');
          });
        }
        step();
      });
    }

    var btnBackfill = document.getElementById('evotBtnEnqueueBackfill');
    if (btnBackfill) {
      btnBackfill.addEventListener('click', function () {
        var checked = [];
        document.querySelectorAll('#evotAutoTypesBox input[type="checkbox"]:checked').forEach(function (cb) {
          if (cb.value) checked.push(cb.value);
        });
        if (!checked.length) {
          toast('请先至少勾选一个内容类型（文章 / 页面 / 产品）！');
          return;
        }
        btnBackfill.disabled = true;
        toast('正在扫描未满 95% 的存量内容并送入待译队列...');
        api('/queue/enqueue', 'POST', { untranslated_only: true, post_types: checked }).then(function (res) {
          btnBackfill.disabled = false;
          toast((res && res.message) ? res.message : '存量扫描入队完成');
          if (res && res.ok && res.enqueued > 0) {
            setTimeout(function () { window.location.reload(); }, 1200);
          }
        }).catch(function () {
          btnBackfill.disabled = false;
          toast('存量入队请求失败，请检查网络后重试');
        });
      });
    }

    function runBrandDetect(useLlm, btn) {
      if (btn) btn.disabled = true;
      var metaEl = document.getElementById('evotBrandDetectMeta');
      toast(useLlm ? '正在读取首页 / About / Contact 并用 AI 深度润色...' : '正在从首页 / About / Contact 自动提取品牌人设与术语锁...');
      api('/profile/detect', 'POST', { apply: false, merge_terms: true, use_llm: !!useLlm }).then(function (res) {
        if (btn) btn.disabled = false;
        if (!res || !res.ok) {
          toast('提取失败，请检查是否已发布首页 / About / Contact 页面');
          return;
        }
        var ctxEl = document.getElementById('evotBrandContext');
        var termsEl = document.getElementById('evotProtectedTerms');
        if (ctxEl && res.brand_context) {
          ctxEl.value = res.brand_context;
        }
        if (termsEl && res.merged_protected_terms) {
          termsEl.value = res.merged_protected_terms;
        }
        var srcNames = (res.sources || []).map(function (s) { return s.title || s.slug || s.role; });
        var summary = '已自动扫描：' + (srcNames.length ? srcNames.join(' · ') : '站点标题与副标题')
          + '，共识别 ' + ((res.terms || []).length) + ' 个禁译词并合并至下方输入框'
          + (res.used_llm ? '（已用大模型润色）' : '（零 API 费本地提取）')
          + '——可直接手动微调后点击保存。';
        if (metaEl) {
          metaEl.textContent = summary;
          metaEl.style.display = 'block';
        }
        toast('提取完成！请核对或手动微调后点击保存');
      });
    }

    var btnDetect = document.getElementById('evotBtnDetectBrand');
    if (btnDetect) {
      btnDetect.addEventListener('click', function () { runBrandDetect(false, btnDetect); });
    }
    var btnDetectLlm = document.getElementById('evotBtnDetectBrandLlm');
    if (btnDetectLlm) {
      btnDetectLlm.addEventListener('click', function () { runBrandDetect(true, btnDetectLlm); });
    }

    function triggerSiteAudit(fullSite, btn) {
      if (btn) btn.disabled = true;
      toast(fullSite ? '正在启动深度全量漏翻体检（后台异步分片扫描）...' : '正在启动全站漏翻体检（后台异步分片扫描）...');
      api('/audit/run', 'POST', { full_site: !!fullSite, sync: false, notify: false }).then(function (res) {
        if (btn) btn.disabled = false;
        toast((res && res.message) ? res.message : '已启动全站漏翻体检');
        if (res && res.ok) {
          setTimeout(function () { window.location.reload(); }, 1000);
        }
      }).catch(function () {
        if (btn) btn.disabled = false;
        toast('启动体检失败，请检查网络连接。');
      });
    }

    var btnRunAudit = document.getElementById('evotBtnRunAudit');
    if (btnRunAudit) {
      btnRunAudit.addEventListener('click', function () { triggerSiteAudit(false, btnRunAudit); });
    }
    var btnRunAuditFull = document.getElementById('evotBtnRunAuditFull');
    if (btnRunAuditFull) {
      btnRunAuditFull.addEventListener('click', function () { triggerSiteAudit(true, btnRunAuditFull); });
    }

    var btnRebuildSnap = document.getElementById('evotBtnRebuildSnapshots');
    if (btnRebuildSnap) {
      btnRebuildSnap.addEventListener('click', function () {
        btnRebuildSnap.disabled = true;
        toast('正在重建全部 O(1) PHP 编译快照并刷新 OPcache / EvolutionCache...');
        api('/snapshots/rebuild', 'POST', {}).then(function (res) {
          btnRebuildSnap.disabled = false;
          if (res && res.ok) {
            toast('重建完成：重编 ' + (res.recompiled || 0) + ' 个快照，清理 ' + (res.flushed || 0) + ' 个旧文件！');
          } else {
            toast((res && res.error) ? res.error : '重建快照失败');
          }
        }).catch(function () {
          btnRebuildSnap.disabled = false;
          toast('重建快照请求异常，请重试。');
        });
      });
    }

    var btnCopyAuditPrompt = document.getElementById('evotBtnCopyAuditPrompt');
    if (btnCopyAuditPrompt) {
      btnCopyAuditPrompt.addEventListener('click', function () {
        if (btnCopyAuditPrompt.disabled) return;
        var txt = btnCopyAuditPrompt.getAttribute('data-prompt') || '';
        if (!txt) return;
        copyText(txt, '已复制 AI Agent 接管补翻指令！');
      });
    }

    // v1.4.3: Auto-silent 2s AJAX tick poller whenever the audit card opens in `running` state (no waiting on cached WP-Cron).
    var auditCard = document.getElementById('evotAuditCard');
    var auditTickLoopOn = false;
    var auditTickTimer = null;
    var btnAuditTick = document.getElementById('evotBtnAuditTickLoop');
    if (auditCard && btnAuditTick) {
      var box = document.getElementById('evotAuditTickBox');
      var chip = document.getElementById('evotAuditStatusChip');
      var copyBtn = document.getElementById('evotBtnCopyAuditPrompt');

      function tickStep() {
        if (!auditTickLoopOn) return;
        api('/audit/tick', 'POST', {}).then(function (res) {
          if (!res || !res.ok || !res.summary) {
            auditTickLoopOn = false;
            btnAuditTick.textContent = '继续自动推进';
            if (box) box.textContent = '推进异常，可点击继续自动推进重试。';
            return;
          }
          var sm = res.summary;
          var total = Math.max(sm.scanned || 0, sm.total_targets || 0);
          var prog = (sm.scanned || 0) + '/' + total;
          if (chip) chip.textContent = sm.status === 'done' ? ((sm.class_a_pages || 0) > 0 ? ('A类待补翻 ' + sm.class_a_pages + ' 页') : '全站无未译内容') : ('扫描中 (' + prog + ')');
          if (copyBtn && sm.status === 'running') {
            copyBtn.textContent = '扫描中 (' + prog + ')，完成后可一键复制';
          }
          if (box) {
            box.style.display = 'block';
            box.textContent = '已扫描 ' + prog + ' 页 · A 类待补翻 ' + (sm.class_a_pages || 0) + ' 页 · 开发者参考提示 ' + (sm.class_b_count || 0) + ' 条';
          }
          if (sm.status === 'done') {
            auditTickLoopOn = false;
            toast('全站漏翻体检已全部完成，正在刷新呈现完整报告与接管指令！');
            setTimeout(function () { window.location.reload(); }, 900);
            return;
          }
          if (auditTickLoopOn) {
            auditTickTimer = setTimeout(tickStep, 2000);
          }
        }).catch(function () {
          auditTickLoopOn = false;
          btnAuditTick.textContent = '继续自动推进';
          if (box) box.textContent = '网络请求中断，可点击继续自动推进（进度已持久化不重扫）。';
        });
      }

      function startAuditPoller(initialDelayMs) {
        if (auditTickLoopOn) return;
        auditTickLoopOn = true;
        btnAuditTick.textContent = '暂停自动推进';
        if (box) box.style.display = 'block';
        auditTickTimer = setTimeout(tickStep, initialDelayMs);
      }

      btnAuditTick.addEventListener('click', function () {
        if (auditTickLoopOn) {
          auditTickLoopOn = false;
          if (auditTickTimer) clearTimeout(auditTickTimer);
          btnAuditTick.textContent = '继续自动推进';
          toast('已暂停自动推进，可随时继续。');
          return;
        }
        startAuditPoller(200);
      });

      if (auditCard.getAttribute('data-audit-status') === 'running') {
        startAuditPoller(2000);
      }
    }

    // v1.4.2: 1-click permanently ignore technical `data-*` attribute from Class-B audit hints.
    var classBTable = document.getElementById('evotAuditClassBTable');
    if (classBTable) {
      classBTable.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-ignore-attr]');
        if (!btn || btn.disabled) return;
        var attrName = btn.getAttribute('data-ignore-attr') || '';
        if (!attrName) return;
        btn.disabled = true;
        api('/audit/ignore-attr', 'POST', { attr: attrName }).then(function (res) {
          if (res && res.ok) {
            var rows = classBTable.querySelectorAll('tr[data-classb-attr]');
            rows.forEach(function (tr) {
              if (tr.getAttribute('data-classb-attr') === attrName) {
                tr.remove();
              }
            });
            var cntEl = document.getElementById('evotAuditClassBCnt');
            if (cntEl && res.summary) {
              cntEl.textContent = String(res.summary.class_b_count || 0);
            }
            if (res.summary && (res.summary.class_b_count || 0) === 0) {
              var wrap = document.getElementById('evotAuditClassBWrap');
              if (wrap) wrap.remove();
            }
            toast(res.message || ('已永久忽略 ' + attrName));
          } else {
            btn.disabled = false;
            toast((res && res.error) ? res.error : '忽略操作失败');
          }
        }).catch(function () {
          btn.disabled = false;
          toast('请求失败，请检查网络连接。');
        });
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    initTabs();
    initStudioEvents();
    initFePreview();
    initActions();
  });
})();
