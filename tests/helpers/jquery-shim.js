// Minimal jQuery-compatible shim for running assets/js/scripts.js in offline Playwright tests.
(function (global) {
	function toElements(selector, context) {
		if (!selector) {
			return [];
		}
		if (selector instanceof JQ) {
			return selector._els.slice();
		}
		if (typeof selector === 'string') {
			const trimmed = selector.trim();
			if (trimmed.startsWith('<')) {
				const template = document.createElement('template');
				template.innerHTML = trimmed;
				return Array.from(template.content.childNodes);
			}
			const root = context || document;
			return Array.from(root.querySelectorAll(trimmed));
		}
		if (selector === document || selector === window || selector.nodeType) {
			return [selector];
		}
		if (Array.isArray(selector) || typeof selector.length === 'number') {
			return Array.from(selector);
		}
		return [];
	}

	function JQ(selector, context) {
		this._els = toElements(selector, context);
		this.length = this._els.length;
		for (let i = 0; i < this._els.length; i++) {
			this[i] = this._els[i];
		}
	}

	JQ.prototype.ready = function (fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', () => fn(jQuery));
		} else {
			fn(jQuery);
		}
		return this;
	};

	JQ.prototype.find = function (selector) {
		const found = [];
		this._els.forEach((el) => {
			if (el && el.querySelectorAll) {
				el.querySelectorAll(selector).forEach((child) => {
					if (!found.includes(child)) {
						found.push(child);
					}
				});
			}
		});
		return new JQ(found);
	};

	JQ.prototype.each = function (fn) {
		this._els.forEach((el, idx) => fn.call(el, idx, el));
		return this;
	};

	JQ.prototype.on = function (events, fn) {
		const names = String(events).trim().split(/\s+/);
		this._els.forEach((el) => {
			names.forEach((eventName) => {
				el.addEventListener(eventName, function (e) {
					if (!('originalEvent' in e)) {
						Object.defineProperty(e, 'originalEvent', {
							value: e,
							configurable: true,
						});
					}
					fn.call(el, e);
				});
			});
		});
		return this;
	};

	JQ.prototype.attr = function (name, value) {
		if (arguments.length === 1) {
			const el = this._els[0];
			if (!el || !el.getAttribute) {
				return undefined;
			}
			const val = el.getAttribute(name);
			return val === null ? undefined : val;
		}
		this._els.forEach((el) => {
			if (el && el.setAttribute) {
				el.setAttribute(name, String(value));
			}
		});
		return this;
	};

	JQ.prototype.removeAttr = function (name) {
		this._els.forEach((el) => {
			if (el && el.removeAttribute) {
				el.removeAttribute(name);
			}
		});
		return this;
	};

	JQ.prototype.prop = function (name, value) {
		if (arguments.length === 1) {
			return this._els[0] ? this._els[0][name] : undefined;
		}
		this._els.forEach((el) => {
			el[name] = value;
		});
		return this;
	};

	JQ.prototype.val = function (value) {
		if (arguments.length === 0) {
			return this._els[0] ? this._els[0].value : undefined;
		}
		this._els.forEach((el) => {
			el.value = value;
		});
		return this;
	};

	JQ.prototype.text = function (value) {
		if (arguments.length === 0) {
			return this._els.map((el) => el.textContent || '').join('');
		}
		this._els.forEach((el) => {
			el.textContent = value == null ? '' : String(value);
		});
		return this;
	};

	JQ.prototype.html = function (value) {
		if (arguments.length === 0) {
			return this._els[0] ? this._els[0].innerHTML : undefined;
		}
		this._els.forEach((el) => {
			el.innerHTML = value == null ? '' : String(value);
		});
		return this;
	};

	JQ.prototype.addClass = function (classes) {
		const list = String(classes).trim().split(/\s+/).filter(Boolean);
		this._els.forEach((el) => {
			if (el && el.classList) {
				list.forEach((cls) => el.classList.add(cls));
			}
		});
		return this;
	};

	JQ.prototype.removeClass = function (classes) {
		const list = String(classes).trim().split(/\s+/).filter(Boolean);
		this._els.forEach((el) => {
			if (el && el.classList) {
				list.forEach((cls) => el.classList.remove(cls));
			}
		});
		return this;
	};

	JQ.prototype.css = function (prop, value) {
		this._els.forEach((el) => {
			if (el && el.style) {
				el.style[prop] = value;
			}
		});
		return this;
	};

	JQ.prototype.hide = function () {
		this._els.forEach((el) => {
			if (el && el.style) {
				el.style.display = 'none';
			}
		});
		return this;
	};

	JQ.prototype.show = function () {
		this._els.forEach((el) => {
			if (el && el.style) {
				el.style.display = '';
			}
		});
		return this;
	};

	JQ.prototype.empty = function () {
		this._els.forEach((el) => {
			el.innerHTML = '';
		});
		return this;
	};

	JQ.prototype.remove = function () {
		this._els.forEach((el) => {
			if (el && el.parentNode) {
				el.parentNode.removeChild(el);
			}
		});
		return this;
	};

	JQ.prototype.append = function (html) {
		this._els.forEach((el) => {
			el.insertAdjacentHTML('beforeend', html);
		});
		return this;
	};

	function jQuery(selector, context) {
		return new JQ(selector, context);
	}

	global.jQuery = jQuery;
	global.$ = jQuery;
})(window);
