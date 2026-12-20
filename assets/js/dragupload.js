/**
 * 彩虹外链网盘 - 全站拖拽/粘贴上传悬浮球
 * - 任意页面拖入文件或 Ctrl+V 粘贴文件/截图即可上传（走 ajax.php 分片协议，支持秒传、云存储直传、目标文件夹）
 * - 上传历史 localStorage 持久化，跨页面保留，直到手动清空
 * 依赖：footer.php 注入 window.__PAN_UPLOAD_CONF；assets/css/dragupload.css；SparkMD5
 */
(function () {
	'use strict';
	if (typeof window.__PAN_UPLOAD_CONF === 'undefined') return;
	var CONF = window.__PAN_UPLOAD_CONF;
	if (!CONF.canUpload) return;

	var HASH_CHUNK = 2 * 1024 * 1024;
	var HIST_KEY = 'PAN_UPLOAD_HISTORY_V1';
	var HIST_MAX = 50;
	var state = {
		items: [], history: [], seq: 0, processing: false, panelOpen: false,
		showPublic: true, dragDepth: 0, csrf: CONF.csrf,
		folderId: 0, foldersLoaded: false, folders: [], uploadTag: '', uploadDes: ''
	};

	/* ---------------- 工具 ---------------- */
	function fmtSize(b) {
		if (!isFinite(b)) b = 0;
		var u = ['B', 'KB', 'MB', 'GB'], i = 0;
		while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
		return (i === 0 ? b : b.toFixed(2)) + u[i];
	}
	function fmtSpeed(bps) {
		if (!isFinite(bps) || bps <= 0) return '';
		return fmtSize(bps) + '/s';
	}
	function fmtDur(sec) {
		sec = Math.max(0, Math.round(sec));
		var m = Math.floor(sec / 60), s = sec % 60;
		return m > 0 ? m + '分' + (s < 10 ? '0' : '') + s + '秒' : s + '秒';
	}
	function fmtTime(ts) {
		var d = new Date(ts), now = new Date();
		var hh = ('0' + d.getHours()).slice(-2), mm = ('0' + d.getMinutes()).slice(-2);
		var day = d.getMonth() === now.getMonth() && d.getDate() === now.getDate()
			? '今天 ' : (d.getMonth() + 1) + '/' + d.getDate() + ' ';
		return day + hh + ':' + mm;
	}
	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function shortName(n) { return n.length > 18 ? n.slice(0, 8) + '…' + n.slice(-8) : n; }

	/* ---------------- 上传历史（localStorage 持久化） ---------------- */
	function loadHistory() {
		try {
			var raw = localStorage.getItem(HIST_KEY);
			var arr = raw ? JSON.parse(raw) : [];
			if (Object.prototype.toString.call(arr) === '[object Array]') state.history = arr;
		} catch (e) { state.history = []; }
	}
	function saveHistory() {
		try { localStorage.setItem(HIST_KEY, JSON.stringify(state.history.slice(0, HIST_MAX))); } catch (e) { }
	}
	function pushHistory(it, type) {
		state.history.unshift({
			name: it.name, size: it.size, hash: it.hash || '',
			status: type, elapsed: it.elapsed || '', ts: Date.now(),
			folder: currentFolderName()
		});
		if (state.history.length > HIST_MAX) state.history = state.history.slice(0, HIST_MAX);
		saveHistory();
	}
	function clearHistory() {
		state.history = [];
		try { localStorage.removeItem(HIST_KEY); } catch (e) { }
		renderAll();
		toast('已清空上传历史');
	}
	function currentFolderName() {
		var sel = state.dom && state.dom.panel ? state.dom.panel.querySelector('#pduFolder') : null;
		if (sel && sel.selectedIndex >= 0) return sel.options[sel.selectedIndex].text.replace(/^　+/g, '');
		return '根目录';
	}

	/* ---------------- DOM 构建 ---------------- */
	function build() {
		try {
			loadHistory();

			var overlay = document.createElement('div');
			overlay.className = 'pdu-overlay';
			overlay.innerHTML = '<span>松开鼠标，上传到网盘</span>';
			document.body.appendChild(overlay);

			var toastEl = document.createElement('div');
			toastEl.className = 'pdu-toast';
			document.body.appendChild(toastEl);

			var ball = document.createElement('div');
			ball.className = 'pdu-ball';
			ball.id = 'pduBall';
			ball.title = '上传队列 / 最近上传';
			ball.innerHTML =
				'<svg class="pdu-ring" viewBox="0 0 56 56">' +
				'<circle cx="28" cy="28" r="25" fill="rgba(0,0,0,.25)" stroke="none"></circle>' +
				'<circle class="pdu-ringfg" cx="28" cy="28" r="25" fill="none" stroke="#ffd54f" stroke-width="5" stroke-linecap="round"' +
				' stroke-dasharray="157" stroke-dashoffset="157" transform="rotate(-90 28 28)"></circle></svg>' +
				'<div class="pdu-core"><i class="fa fa-cloud-upload" aria-hidden="true"></i></div>' +
				'<div class="pdu-pct"></div>' +
				'<div class="pdu-badge">0</div>';
			document.body.appendChild(ball);

			var panel = document.createElement('div');
			panel.className = 'pdu-panel';
			panel.innerHTML =
				'<div class="pdu-panel-head"><b><i class="fa fa-cloud-upload"></i> 上传队列</b>' +
				'<span class="pdu-global"></span><span class="pdu-close" title="收起 (Esc)">✕</span></div>' +
				'<div class="pdu-panel-sub">' +
				'<label title="勾选后上传的文件将显示在首页列表"><input type="checkbox" id="pduShow"' + (state.showPublic ? ' checked' : '') + '> 在首页显示</label>' +
				'<span class="pdu-folder-wrap"><i class="fa fa-folder-open" title="上传到的文件夹"></i>' +
				'<select id="pduFolder" class="pdu-select" title="选择上传到的文件夹"><option value="0">根目录</option></select></span>' +
				'<span class="pdu-folder-wrap"><i class="fa fa-tags" title="给本次上传的文件加标签"></i>' +
				'<input id="pduTag" class="pdu-input" type="text" maxlength="255" placeholder="标签，逗号分隔" title="给本次上传的文件加标签，可留空"></span>' +
				'<span class="pdu-folder-wrap"><i class="fa fa-sticky-note-o" title="给本次上传的文件加备注"></i>' +
				'<input id="pduDes" class="pdu-input" type="text" maxlength="1000" placeholder="备注描述" title="给本次上传的文件加备注，可留空"></span>' +
				'</div>' +
				'<div class="pdu-panel-list" id="pduList"></div>' +
				'<div class="pdu-panel-foot">' +
				'<button type="button" class="pdu-btn-mini" id="pduPick"><i class="fa fa-folder-open-o"></i> 选择文件</button>' +
				'<span class="pdu-foot-links">' +
				'<span class="pdu-clear" id="pduClearDone" title="清除当前队列中已完成的任务">清除已完成</span> · ' +
				'<span class="pdu-clear" id="pduClearHist" title="清空所有历史记录">清空历史</span></span>' +
				'<span class="pdu-summary"></span></div>';
			document.body.appendChild(panel);

			var fileInput = document.createElement('input');
			fileInput.type = 'file';
			fileInput.multiple = true;
			fileInput.className = 'pdu-file-hid';
			fileInput.setAttribute('style', 'display:none!important;position:fixed;left:-9999px;top:-9999px;width:0;height:0;opacity:0;');
			fileInput.addEventListener('change', function () {
				enqueue(fileInput.files);
				fileInput.value = '';
			});
			document.body.appendChild(fileInput);

			state.dom = { overlay: overlay, toast: toastEl, ball: ball, panel: panel };

			ball.addEventListener('click', function () { togglePanel(); });
			panel.querySelector('.pdu-close').addEventListener('click', function () { togglePanel(false); });
			panel.querySelector('#pduClearDone').addEventListener('click', function () {
				state.items = state.items.filter(function (it) {
					return it.status !== 'done' && it.status !== 'instant' && it.status !== 'fail';
				});
				renderAll();
			});
			panel.querySelector('#pduClearHist').addEventListener('click', function () {
				layerSafeConfirm('确定清空所有上传历史记录吗？', clearHistory);
			});
			panel.querySelector('#pduShow').addEventListener('change', function () { state.showPublic = this.checked; });
			panel.querySelector('#pduFolder').addEventListener('change', function () { state.folderId = parseInt(this.value, 10) || 0; });
			panel.querySelector('#pduTag').addEventListener('input', function () { state.uploadTag = this.value; });
			panel.querySelector('#pduDes').addEventListener('input', function () { state.uploadDes = this.value; });
			panel.querySelector('#pduPick').addEventListener('click', function () { fileInput.click(); });

			document.addEventListener('dragenter', function (e) {
				if (!hasFiles(e)) return;
				e.preventDefault();
				state.dragDepth++;
				overlay.style.display = 'flex';
			});
			document.addEventListener('dragover', function (e) {
				if (!hasFiles(e)) return;
				e.preventDefault();
			});
			document.addEventListener('dragleave', function (e) {
				if (!hasFiles(e)) return;
				state.dragDepth--;
				if (state.dragDepth <= 0) { state.dragDepth = 0; overlay.style.display = 'none'; }
			});
			document.addEventListener('drop', function (e) {
				if (!hasFiles(e)) return;
				e.preventDefault();
				state.dragDepth = 0;
				overlay.style.display = 'none';
				var t = e.target;
				if (t.closest && t.closest('#fileInput')) return;
				if (t.closest && t.closest('.pdu-panel')) return;
				enqueue(e.dataTransfer.files);
			});

			/* Ctrl+V / 右键粘贴 文件或截图直接上传 */
			document.addEventListener('paste', function (e) {
				var t = e.target;
				if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) return;
				var files = e.clipboardData && e.clipboardData.files;
				if (files && files.length) {
					e.preventDefault();
					enqueue(files);
				}
			});

			document.addEventListener('keydown', function (e) {
				if ((e.key === 'Escape' || e.keyCode === 27) && state.panelOpen) togglePanel(false);
			});

			setInterval(tick, 500);
			renderAll();
		} catch (err) { /* 静默失败，不影响页面 */ }
	}
	function hasFiles(e) {
		var dt = e.dataTransfer;
		if (!dt) return false;
		for (var i = 0; i < dt.types.length; i++) {
			if (dt.types[i] === 'Files') return true;
		}
		return false;
	}
	function togglePanel(force) {
		state.panelOpen = typeof force === 'boolean' ? force : !state.panelOpen;
		state.dom.panel.classList.toggle('pdu-open', state.panelOpen);
		//每次打开都刷新目录树，新建文件夹后无需刷新整页即可选到
		if (state.panelOpen) loadFolders(true);
	}
	function layerSafeConfirm(msg, onOk) {
		if (typeof layer !== 'undefined' && layer.confirm) {
			layer.confirm(msg, { btn: ['确定', '取消'], icon: 0 }, function () { layer.closeAll(); onOk(); });
		} else if (window.confirm(msg)) {
			onOk();
		}
	}

	/* ---------------- 文件夹 ---------------- */
	/* 复用服务端 folder_tree 接口，返回值已含 children，
	   避免各端重复实现树构建（此前本文件与 admin/file.php 各写一套且逻辑不一致）*/
	function loadFolders(force) {
		if (state.foldersLoaded && !force) return;
		state.foldersLoaded = true;
		apiGet('./ajax.php?act=folder_tree').then(function (data) {
			if (!data || data.code !== 0 || !data.tree) return;
			var sel = state.dom.panel.querySelector('#pduFolder');
			if (!sel) return;
			//若上传页已选择目标文件夹，优先保持一致
			var want = sel.getAttribute('data-want-fid');
			var cur = want !== null && want !== '' ? parseInt(want, 10) : state.folderId;
			var html = '<option value="0">根目录</option>';
			var walk = function (nodes, prefix) {
				nodes.forEach(function (n) {
					html += '<option value="' + parseInt(n.fid, 10) + '">' + esc(prefix + n.name) + '</option>';
					if (n.children && n.children.length) walk(n.children, prefix + '　');
				});
			};
			walk(data.tree, '');
			sel.innerHTML = html;
			var found = sel.querySelector('option[value="' + cur + '"]');
			if (found) { sel.value = String(cur); state.folderId = cur; }
			else { sel.value = '0'; state.folderId = 0; }
			sel.removeAttribute('data-want-fid');
		})['catch'](function () { state.foldersLoaded = false; });
	}

	/* ---------------- 提示 ---------------- */
	var toastTimer = null;
	function toast(msg, sticky) {
		state.dom.toast.innerHTML = msg;
		state.dom.toast.style.display = 'block';
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { state.dom.toast.style.display = 'none'; }, sticky ? 6000 : 2600);
	}

	/* ---------------- 队列 ---------------- */
	function enqueue(files) {
		var added = 0;
		Array.prototype.forEach.call(files, function (file) {
			var it = {
				id: ++state.seq, file: file, name: file.name || ('粘贴的文件#' + state.seq), size: file.size,
				status: 'wait', pct: 0, loaded: 0, speedTxt: '', bps: 0, startTs: 0, endTs: 0, elapsed: '-', fid: 0, hash: ''
			};
			if (CONF.maxSize > 0 && file.size > CONF.maxSize * 1024 * 1024) {
				it.status = 'fail'; it.msg = '超过大小限制 ' + CONF.maxSize + 'MB'; it.endTs = Date.now();
			}
			state.items.push(it); added++;
		});
		if (added > 0) { renderAll(); togglePanel(true); kick(); }
	}
	function kick() { if (!state.processing) { state.processing = true; next(); } }
	function next() {
		var it = null, i;
		for (i = 0; i < state.items.length; i++) { if (state.items[i].status === 'wait') { it = state.items[i]; break; } }
		if (!it) { state.processing = false; renderAll(); return; }
		runItem(it).then(function () { next(); }, function () { next(); });
	}

	function runItem(it) {
		it.startTs = Date.now(); it.loaded = 0; it.pct = 0;
		it.status = 'hash'; renderRow(it);
		return hashFile(it).then(function (hash) {
			it.hash = hash;
			it.status = 'pre'; it.msg = '请求服务器…'; renderRow(it);
			return preUpload(it);
		}).then(function (r) {
			if (r.code === 1) { it.fid = r.id || 0; finish(it, 'instant'); return null; }
			if (r.third) {
				it.status = 'up'; it.msg = '直传云存储…'; renderRow(it);
				return uploadThird(it, r.url, r.post).then(function () { return completeUpload(it); }).then(function (r2) {
					if (r2.code === 1) finish(it, 'done'); else fail(it, r2.msg || '保存失败');
				});
			}
			var chunkSize = r.chunksize || 8 * 1024 * 1024;
			var chunks = Math.max(1, Math.ceil(it.size / chunkSize));
			it.status = 'up'; it._curBase = 0; it._smT = 0; it._smB = 0; it.msg = ''; renderRow(it);
			var chain = Promise.resolve(), lastResp = null, i;
			var loop = function (chunk) {
				chain = chain.then(function () {
					if (it.status === 'fail' || it.status === 'done') return null;
					var start = (chunk - 1) * chunkSize;
					var end = Math.min(start + chunkSize, it.size);
					it._curBase = start;
					return uploadPart(it, it.file.slice(start, end), chunk).then(function (resp) {
						lastResp = resp;
						it.loaded = end;
						if (chunk < chunks) it.pct = Math.floor(it.loaded / it.size * 100);
						renderRow(it);
						return null;
					});
				});
				return chain;
			};
			for (i = 1; i <= chunks; i++) loop(i);
			return chain.then(function () {
				if (it.status === 'fail' || it.status === 'done') return null;
				if (lastResp && lastResp.code === 1) finish(it, 'done');
				else fail(it, (lastResp && lastResp.msg) || '上传失败');
			});
		})['catch'](function (msg) {
			fail(it, typeof msg === 'string' ? msg : '上传失败');
		});
	}

	function finish(it, type) {
		it.status = type; it.pct = 100; it.loaded = it.size; it.endTs = Date.now();
		it.elapsed = fmtDur((it.endTs - it.startTs) / 1000);
		pushHistory(it, type);
		renderAll(); updateBall();
		toast('「' + esc(shortName(it.name)) + '」' + (type === 'instant' ? '秒传成功！' : '上传成功，用时 ' + it.elapsed));
	}
	function fail(it, msg) {
		if (it.status === 'done' || it.status === 'instant') return;
		it.status = 'fail'; it.msg = msg || '失败'; it.endTs = Date.now();
		it.elapsed = fmtDur((it.endTs - it.startTs) / 1000);
		pushHistory(it, 'fail');
		renderAll(); updateBall();
		toast('<span class="pdu-err">「' + esc(shortName(it.name)) + '」' + esc(it.msg) + '</span>');
	}

	/* ---------------- 网络 ---------------- */
	function parseJson(t) {
		try { return JSON.parse(t); } catch (e) { throw '服务器返回异常'; }
	}
	function apiPost(url, params, retryDone) {
		params = Object.assign({}, params, { csrf_token: state.csrf });
		return fetch(url, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: new URLSearchParams(params).toString()
		}).then(function (r) { return r.text(); }).then(parseJson).then(function (data) {
			if ((data.code === -1 || data.code === 403) && /CSRF|参数校验/i.test(data.msg || '') && !retryDone) {
				return refreshToken().then(function () { return apiPost(url, params, true); });
			}
			return data;
		})['catch'](function (e) { throw (typeof e === 'string' ? e : '网络错误'); });
	}
	function apiGet(url) {
		return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(parseJson)['catch'](function () { return null; });
	}
	function refreshToken() {
		return fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
			var m = html.match(/<meta[^>]*name="pan-csrf"[^>]*content="([a-f0-9]{32})"/i) ||
					html.match(/name="csrf_token"[^>]*value="([a-f0-9]{32})"/i) ||
					html.match(/id="csrf_token"[^>]*value="([a-f0-9]{32})"/i);
			if (m) state.csrf = m[1];
		})['catch'](function () { });
	}
	function preUpload(it) {
		return apiPost('./ajax.php?act=pre_upload', {
			name: it.name, hash: it.hash, size: it.size, fid: state.folderId,
			show: state.showPublic ? '1' : '0', ispwd: '0', pwd: '',
			tag: state.uploadTag || '', des: state.uploadDes || ''
		}).then(function (data) {
			if (data.code === 0 || data.code === 1) return data;
			throw (data.msg || '预上传失败');
		});
	}
	function completeUpload(it) {
		return apiPost('./ajax.php?act=complete_upload', { hash: it.hash }).then(function (data) {
			if (data.code === 0 || data.code === 1) return data;
			throw (data.msg || '保存失败');
		});
	}
	function uploadPart(it, blob, chunk) {
		return new Promise(function (resolve, reject) {
			sendChunk(resolve, reject);
			function sendChunk(res, rej) {
				var fd = new FormData();
				fd.append('file', blob, it.name + '.part' + chunk);
				fd.append('hash', it.hash);
				fd.append('chunk', chunk);
				fd.append('csrf_token', state.csrf);
				sendFormData('./ajax.php?act=upload_part', fd, it, res, rej, function () {
					return refreshToken().then(function () { sendChunk(res, rej); });
				}, true);
			}
		});
	}
	function sendFormData(url, fd, it, resolve, reject, csrfRetry, allowRetry) {
		var xhr = new XMLHttpRequest();
		xhr.open('POST', url, true);
		xhr.upload.onprogress = function (e) {
			if (!e.lengthComputable) return;
			var base = it.status === 'up' ? (it._curBase || 0) : 0;
			var curLoaded = base + e.loaded;
			var now = Date.now();
			if (!it._smT || now - it._smT >= 400) {
				var dBytes = curLoaded - (it._smB || 0), dT = (now - (it._smT || now)) / 1000;
				if (dT > 0 && dBytes >= 0) { it.bps = dBytes / dT; it.speedTxt = fmtSpeed(it.bps); }
				it._smT = now; it._smB = curLoaded;
			}
			it.loaded = curLoaded;
			it.pct = Math.min(99, Math.floor(curLoaded / it.size * 100));
			renderRow(it); updateBall();
		};
		xhr.onerror = function () { reject('网络错误'); };
		xhr.onload = function () {
			var data;
			try { data = JSON.parse(xhr.responseText); } catch (e) { reject('服务器返回异常'); return; }
			if ((data.code === -1 || data.code === 403) && /CSRF|参数校验/i.test(data.msg || '') && csrfRetry && allowRetry) {
				allowRetry = false;
				csrfRetry();
				return;
			}
			if (data.code === 0 || data.code === 1) resolve(data);
			else reject(data.msg || '上传失败');
		};
		xhr.send(fd);
	}
	function uploadThird(it, url, post) {
		return new Promise(function (resolve, reject) {
			var fd = new FormData(), k;
			for (k in post) fd.append(k, post[k]);
			fd.append('file', it.file, it.name);
			var xhr = new XMLHttpRequest();
			xhr.open('POST', url, true);
			xhr.upload.onprogress = function (e) {
				if (!e.lengthComputable) return;
				it.loaded = e.loaded;
				it.pct = Math.min(99, Math.floor(e.loaded / it.size * 100));
				renderRow(it); updateBall();
			};
			xhr.onload = function () { if (xhr.status >= 200 && xhr.status < 400) resolve(); else reject('直传云存储失败'); };
			xhr.onerror = function () { reject('直传云存储失败'); };
			xhr.send(fd);
		});
	}
	function hashFile(it) {
		return new Promise(function (resolve, reject) {
			if (!window.SparkMD5) { reject('哈希组件加载失败'); return; }
			var spark = new SparkMD5.ArrayBuffer();
			var slice = File.prototype.slice;
			var chunks = Math.ceil(it.size / HASH_CHUNK) || 1, cur = 0;
			var fr = new FileReader();
			fr.onload = function (e) {
				spark.append(e.target.result);
				cur++;
				it.pct = Math.floor(cur / chunks * 100);
				it.msg = '校验MD5 ' + it.pct + '%';
				renderRow(it);
				if (cur < chunks) loadNext(); else { it.msg = ''; resolve(spark.end()); }
			};
			fr.onerror = function () { reject('读取文件失败'); };
			function loadNext() {
				var start = cur * HASH_CHUNK;
				var end = Math.min(start + HASH_CHUNK, it.size);
				fr.readAsArrayBuffer(slice.call(it.file, start, end));
			}
			loadNext();
		});
	}

	/* ---------------- 渲染 ---------------- */
	function baseRow(cls, name, size) {
		var div = document.createElement('div');
		div.className = cls;
		div.innerHTML =
			'<div class="pdu-item-row1"><span class="pdu-item-name" title="' + esc(name) + '">' + esc(name) + '</span>' +
			'<span class="pdu-item-size">' + fmtSize(size) + '</span></div>' +
			'<div class="pdu-bar"><i></i></div>' +
			'<div class="pdu-item-status"><span class="pdu-st"></span><span class="pdu-meta"></span></div>';
		return div;
	}
	function renderRow(it) {
		var node = document.getElementById('pdu-item-' + it.id);
		if (!node) {
			node = baseRow('pdu-item pdu-st-' + it.status, it.name, it.size);
			node.id = 'pdu-item-' + it.id;
			var empty = document.getElementById('pduEmptyTip');
			if (empty) empty.parentNode.removeChild(empty);
			state.dom.panel.querySelector('#pduList').appendChild(node);
		}
		node.className = 'pdu-item pdu-st-' + it.status;
		node.querySelector('.pdu-bar>i').style.width = it.pct + '%';
		var st = '';
		switch (it.status) {
			case 'wait': st = '等待中…'; break;
			case 'hash': st = it.msg || '校验MD5…'; break;
			case 'pre': st = it.msg || '等待服务器…'; break;
			case 'up': st = '上传中 ' + it.pct + '%' + (it.speedTxt ? ' · ' + it.speedTxt : ''); break;
			case 'instant': st = '<span class="pdu-ok">✔ 秒传成功</span>'; break;
			case 'done':
				st = '<span class="pdu-ok">✔ 上传成功 · 用时 ' + esc(it.elapsed) + '</span>' +
					 '<a href="./file.php?hash=' + it.hash + '" target="_blank">查看</a>';
				break;
			case 'fail': st = '<span class="pdu-err">✘ ' + esc(it.msg) + '</span>'; break;
		}
		node.querySelector('.pdu-st').innerHTML = st;
		var meta = '';
		if (it.status === 'up' || it.status === 'hash' || it.status === 'pre') meta = '已用 ' + fmtDur((Date.now() - it.startTs) / 1000) + ' · ' + fmtSize(it.loaded) + '/' + fmtSize(it.size);
		else if (it.status === 'wait') meta = '排队中';
		else meta = it.elapsed !== '-' ? '总耗时 ' + it.elapsed : '';
		node.querySelector('.pdu-meta').textContent = meta;
	}
	function renderHistRow(rec) {
		var div = document.createElement('div');
		div.className = 'pdu-item pdu-hist pdu-hist-' + rec.status;
		var st, link = '';
		if (rec.status === 'fail') {
			st = '<span class="pdu-err">✘ 失败</span>';
		} else {
			st = '<span class="pdu-ok">✔ ' + (rec.status === 'instant' ? '秒传' : '已上传') + (rec.elapsed ? ' · ' + esc(rec.elapsed) : '') + '</span>';
			if (rec.hash) link = '<a href="./file.php?hash=' + rec.hash + '" target="_blank">查看</a>';
		}
		div.innerHTML =
			'<div class="pdu-item-row1"><span class="pdu-item-name"><i class="fa fa-history pdu-hist-ico"></i> <span title="' + esc(rec.name) + '">' + esc(rec.name) + '</span></span>' +
			'<span class="pdu-item-size">' + fmtSize(rec.size) + '</span></div>' +
			'<div class="pdu-item-status"><span class="pdu-st">' + st +
			(rec.folder ? '<span class="pdu-hist-folder"><i class="fa fa-folder-open-o"></i> ' + esc(rec.folder) + '</span>' : '') + '</span>' +
			'<span class="pdu-meta">' + fmtTime(rec.ts) + link + '</span></div>';
		return div;
	}
	function renderAll() {
		var list = state.dom.panel.querySelector('#pduList');
		list.innerHTML = '';
		var i;
		if (state.history.length > 0) {
			var head = document.createElement('div');
			head.className = 'pdu-hist-head';
			head.innerHTML = '<span><i class="fa fa-history"></i> 最近上传（' + state.history.length + '）</span>';
			list.appendChild(head);
			for (i = 0; i < state.history.length; i++) list.appendChild(renderHistRow(state.history[i]));
		}
		if (state.items.length > 0) {
			if (state.history.length > 0) {
				var div = document.createElement('div');
				div.className = 'pdu-queue-head';
				div.textContent = '本次任务';
				list.appendChild(div);
			}
			for (i = 0; i < state.items.length; i++) renderRow(state.items[i]);
		}
		if (state.history.length === 0 && state.items.length === 0) {
			list.innerHTML = '<div class="pdu-empty" id="pduEmptyTip">把文件拖到页面任意位置，或 Ctrl+V 粘贴截图即可上传</div>';
		}
		updateBall(); updateSummary();
	}
	function updateBall() {
		var ball = state.dom.ball, total = 0, loaded = 0, active = 0, failed = 0, done = 0;
		state.items.forEach(function (it) {
			total += it.size;
			if (it.status === 'done' || it.status === 'instant') { loaded += it.size; done++; }
			else if (it.status === 'fail') { loaded += it.size; failed++; }
			else { loaded += it.loaded || 0; if (it.status !== 'wait') active++; }
		});
		var pct = total > 0 ? Math.round(loaded / total * 100) : 0;
		ball.classList.toggle('pdu-active', active > 0);
		ball.classList.toggle('pdu-failed', failed > 0 && active === 0);
		ball.classList.toggle('pdu-done', done > 0 && active === 0 && failed === 0 && total > 0 && pct >= 100);
		var badge = ball.querySelector('.pdu-badge');
		if (active > 0) { badge.style.display = 'block'; badge.textContent = active; } else badge.style.display = 'none';
		var C = 2 * Math.PI * 25;
		ball.querySelector('.pdu-ringfg').setAttribute('stroke-dasharray', C.toFixed(1));
		ball.querySelector('.pdu-ringfg').setAttribute('stroke-dashoffset', (C * (1 - pct / 100)).toFixed(1));
		ball.querySelector('.pdu-pct').textContent = (active > 0 || (total > 0 && pct < 100)) ? pct + '%' : '';
		var g = state.dom.panel.querySelector('.pdu-global');
		if (g) {
			var sumBps = 0;
			state.items.forEach(function (it) { if (it.status === 'up') sumBps += (it.bps || 0); });
			g.textContent = active > 0 ? ('进行中 ' + pct + '%' + (sumBps > 0 ? ' · ' + fmtSpeed(sumBps) : '')) : '';
		}
	}
	function updateSummary() {
		var s = state.dom.panel.querySelector('.pdu-summary');
		if (!s) return;
		var total = state.items.length, done = 0, failN = 0, costMs = 0;
		state.items.forEach(function (it) {
			if (it.status === 'done' || it.status === 'instant') { done++; costMs += (it.endTs - it.startTs); }
			else if (it.status === 'fail') { failN++; costMs += (it.endTs - it.startTs); }
		});
		if (total === 0 && state.history.length > 0) {
			s.textContent = '历史 ' + state.history.length + ' 条';
			return;
		}
		var txt = '共 ' + total + ' 个 · 完成 ' + done + (failN ? ' · 失败 ' + failN : '');
		if (costMs > 0) txt += ' · 累计用时 ' + fmtDur(costMs / 1000);
		s.textContent = txt;
	}
	function tick() {
		var dirty = false;
		state.items.forEach(function (it) {
			if (it.status === 'up' || it.status === 'hash' || it.status === 'pre') { renderRow(it); dirty = true; }
		});
		if (dirty) { updateBall(); updateSummary(); }
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', build);
	} else {
		build();
	}
})();
