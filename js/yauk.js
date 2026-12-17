$.fn.setUrduInput = function (options) {
	var m = {
		q: 'ق',
		w: 'و',
		e: 'ع',
		r: 'ر',
		t: 'ت',
		y: 'ے',
		u: 'ئ',
		i: 'ی',
		o: 'ہ',
		p: 'پ',
		a: 'ا',
		s: 'س',
		d: 'د',
		f: 'ف',
		g: 'گ',
		h: 'ھ',
		j: 'ج',
		k: 'ک',
		l: 'ل',
		z: 'ز',
		x: 'ش',
		c: 'چ',
		v: 'ط',
		b: 'ب',
		n: 'ن',
		m: 'م',
		'`': 'ً',
		',': '،',
		'.': '۔',
		Q: 'ْ',
		W: 'ّ',
		E: 'ٰ',
		R: 'ڑ',
		T: 'ٹ',
		Y: 'َ',
		U: 'ء',
		I: 'ِ',
		O: 'ۃ',
		P: 'ُ',
		A: 'آ',
		S: 'ص',
		D: 'ڈ',
		G: 'غ',
		H: 'ح',
		J: 'ض',
		K: 'خ',
		Z: 'ذ',
		X: 'ژ',
		C: 'ث',
		V: 'ظ',
		N: 'ں',
		M: '٘',
		'~': 'ٍ',
		'?': '؟',
		F: 'ٔ',
		L: 'ل',
		B: 'ب'
	};
	var urduNumerals = {
		'0': '۰',
		'1': '۱',
		'2': '۲',
		'3': '۳',
		'4': '۴',
		'5': '۵',
		'6': '۶',
		'7': '۷',
		'8': '۸',
		'9': '۹'
	};
	if (options && options.urduNumerals) {
		$.extend(m, urduNumerals);
	}

	function convertChunkProtectTokens(chunk) {
		var out = [];
		for (var x = 0; x < chunk.length; x++) {
			var c = chunk.charAt(x);
			if (c === '{') {
				out.push(c);
				x++;
				while (x < chunk.length && chunk.charAt(x) !== '}') {
					out.push(chunk.charAt(x));
					x++;
				}
				if (x < chunk.length) {
					out.push(chunk.charAt(x));
				}
				continue;
			}
			out.push(m[c] || c);
		}
		return out.join('');
	}

	function isInsideBraces(s, index) {
		var open = s.lastIndexOf('{', index);
		var close = s.lastIndexOf('}', index);
		return open !== -1 && open > close;
	}

	return this.each(function () {
		var $el = $(this);
		if ($el.data('urduKbBound')) {
			return;
		}
		$el.data('urduKbBound', 1);
		if (typeof $el.data('urduKb') === 'undefined') {
			$el.data('urduKb', true);
		}

		// Only convert newly typed/pasted Latin — never remap existing field text
		// (that was destroying English labels + already-correct Urdu templates).
		var last = $el.val();
		$el.off('input.urduKb').on('input.urduKb', function () {
			if ($el.data('urduKb') === false) {
				last = $el.val();
				return;
			}
			var el = this;
			var s = $el.val();
			var pos = typeof el.selectionEnd === 'number' ? el.selectionEnd : s.length;

			if (s === last) {
				return;
			}

			// Single character inserted
			if (s.length === last.length + 1 && pos >= 1) {
				var i = pos - 1;
				var ch = s.charAt(i);
				if (m[ch] && !isInsideBraces(s, i)) {
					var next = s.slice(0, i) + m[ch] + s.slice(i + 1);
					$el.val(next);
					el.selectionStart = el.selectionEnd = pos;
					last = next;
					return;
				}
				last = s;
				return;
			}

			// Paste / multi-insert: convert only the inserted slice
			if (s.length > last.length) {
				var start = 0;
				while (start < last.length && start < s.length && last.charAt(start) === s.charAt(start)) {
					start++;
				}
				var endFromBack = 0;
				while (
					endFromBack < s.length - start &&
					endFromBack < last.length - start &&
					last.charAt(last.length - 1 - endFromBack) === s.charAt(s.length - 1 - endFromBack)
				) {
					endFromBack++;
				}
				var pasteEnd = s.length - endFromBack;
				var chunk = s.slice(start, pasteEnd);
				var newChunk = convertChunkProtectTokens(chunk);
				var merged = s.slice(0, start) + newChunk + s.slice(pasteEnd);
				$el.val(merged);
				el.selectionStart = el.selectionEnd = start + newChunk.length;
				last = merged;
				return;
			}

			// Delete / replace — keep as-is
			last = s;
		});
	});
};

$.fn.setUrduKeyboardEnabled = function (enabled) {
	return this.each(function () {
		$(this).data('urduKb', !!enabled);
	});
};
