/*
 * HSOverlay
 * @version: 5.0.0
 * @author: Preline Labs Ltd.
 * @license: Licensed under MIT and Preline UI Fair Use License (https://preline.co/docs/license.html)
 * Copyright 2024 Preline Labs Ltd.
 */

import {
	afterTransition,
	dispatch,
	getClassProperty,
	stringToBoolean,
} from '../../utils';

import { IOverlay, IOverlayOptions } from './interfaces';
import { TOverlayOptionsAutoCloseEqualityType } from './types';
import { ICollectionItem } from '../../interfaces';
import { IAccessibilityComponent } from '../accessibility-manager/interfaces';
import { BREAKPOINTS } from '../../constants';

import HSBasePlugin from '../base-plugin';
import HSAccessibilityObserver from '../accessibility-manager';

/**
 * 去除 CSS 自定义属性值首尾的引号('lg' → lg,"默认" → 默认)
 * CSS 自定义属性声明 `--name: 'value'` 会把引号作为值的一部分保留
 * 用法 `--name: value`(无引号) 或 `--name: 'value'`(带引号) 都兼容
 */
function stripQuotes(value: string | null | undefined): string {
	if (!value) return '';
	const trimmed = value.trim();
	if (
		(trimmed.startsWith('"') && trimmed.endsWith('"')) ||
		(trimmed.startsWith("'") && trimmed.endsWith("'"))
	) {
		return trimmed.slice(1, -1).trim();
	}
	return trimmed;
}

class HSOverlay extends HSBasePlugin<{}> implements IOverlay {
	private accessibilityComponent: IAccessibilityComponent;
	private lastFocusedToggle: HTMLElement | null = null;
	private initiallyOpened: boolean;

	private readonly hiddenClass: string | null;
	private readonly emulateScrollbarSpace: boolean;
	private readonly isClosePrev: boolean;
	private readonly backdropClasses: string | null;
	private readonly backdropParent: string | HTMLElement | Document;
	private readonly backdropExtraClasses: string | null;
	private readonly animationTarget: HTMLElement | null;
	private readonly isScrollInsideViewport: boolean;
	private onScrollInsideViewportClickListener: ((e: MouseEvent) => void) | null;

	private openNextOverlay: boolean;
	private autoHide: ReturnType<typeof setTimeout> | null;
	private toggleButtons: HTMLElement[];
	public toggleMinifierButtons: HTMLElement[];

	static openedItemsQty = 0;

	public initContainer: HTMLElement | null;
	public isCloseWhenClickInside: boolean;
	public isTabAccessibilityLimited: boolean;
	public isLayoutAffect: boolean;
	public hasAutofocus: boolean;
	public hasDynamicZIndex: boolean;
	public hasAbilityToCloseOnBackdropClick: boolean;
	public openedBreakpoint: number | null;
	public autoClose: number | null;
	public autoCloseEqualityType: TOverlayOptionsAutoCloseEqualityType | null;
	public moveOverlayToBody: number | null;
	public isToggleClassesImmediately: boolean;

	private backdrop: HTMLElement | null;
	private initialZIndex = 0;
	static currentZIndex = 0;

	// linkadmin iframe-modal extension (v2.12)
	private readonly iframeUrl: string | null;
	private readonly iframeTitle: string | null;
	private readonly modalTitle: string | null;
	private readonly size: 'sm' | 'md' | 'lg' | 'xl' | '2xl' | 'full' | null;
	private readonly width: string | null;
	private readonly height: string | null;
	private readonly autoHeight: boolean;
	private readonly autoHeightMin: number;
	private iframeEl: HTMLIFrameElement | null = null;
	private autoHeightObserver: MutationObserver | null = null;
	private autoHeightResizeHandler: (() => void) | null = null;
	private autoHeightTimer: ReturnType<typeof setTimeout> | null = null;
	private cardOpacityObserver: MutationObserver | null = null;

	private onElementClickListener:
		| {
				el: HTMLElement;
				fn: () => void;
		  }[]
		| null;
	private onElementMinifierClickListener:
		| {
				el: HTMLElement;
				fn: () => void;
		  }[]
		| null;
	private onOverlayClickListener: (evt: Event) => void;
	private onBackdropClickListener: () => void;

	constructor(el: HTMLElement, options?: IOverlayOptions, events?: {}) {
		super(el, options, events);

		if (!window.$hsOverlayCollection) {
			window.$hsOverlayCollection = [];
		}

		// Collect all data options from toggles
		this.toggleButtons = Array.from(
			document.querySelectorAll(`[data-hs-overlay="#${this.el.id}"]`),
		);
		const toggleDataOptions = this.collectToggleParameters(this.toggleButtons);

		this.toggleMinifierButtons = Array.from(
			document.querySelectorAll(`[data-hs-overlay-minifier="#${this.el.id}"]`),
		);

		const data = el.getAttribute('data-hs-overlay-options');
		const dataOptions: IOverlayOptions = data ? JSON.parse(data) : {};
		const concatOptions = {
			...dataOptions,
			...toggleDataOptions,
			...options,
		};

		this.hiddenClass = concatOptions?.hiddenClass || 'hidden';
		this.emulateScrollbarSpace = concatOptions?.emulateScrollbarSpace || false;
		this.isClosePrev = concatOptions?.isClosePrev ?? true;
		this.backdropClasses =
			concatOptions?.backdropClasses ??
			'hs-overlay-backdrop transition duration fixed inset-0 bg-gray-900/50 dark:bg-neutral-900/80';
		this.backdropParent =
			typeof concatOptions.backdropParent === 'string'
				? (document.querySelector(concatOptions.backdropParent) as HTMLElement)
				: document.body;
		this.backdropExtraClasses = concatOptions?.backdropExtraClasses ?? '';
		this.moveOverlayToBody = concatOptions?.moveOverlayToBody || null;
		this.isToggleClassesImmediately =
			concatOptions?.isToggleClassesImmediately ??
			stringToBoolean(
				getClassProperty(this.el, '--toggle-classes-immediately', 'false') ||
					'false',
			);

		this.openNextOverlay = false;
		this.autoHide = null;

		// linkadmin iframe-modal extension (v2.12): read from data attrs + CSS modifiers
		// Priority: data-hs-overlay-options JSON > CSS class modifiers > defaults
		// CSS 自定义属性值如果写成 '--size: lg'(无引号)→ 值是 "lg"
		// 如果写成 "--size: 'lg'"(带引号)→ 值是 "'lg'"(引号是值的一部分)
		// 必须 stripQuotes 兼容两种写法
		this.iframeUrl =
			concatOptions?.iframeUrl ??
			(stripQuotes(getClassProperty(this.el, '--iframe-url', '')) || null);
		this.iframeTitle =
			concatOptions?.iframeTitle ??
			(stripQuotes(getClassProperty(this.el, '--iframe-title', '')) || null);
		this.modalTitle =
			concatOptions?.modalTitle ??
			(stripQuotes(getClassProperty(this.el, '--modal-title', '')) || null);
		const rawSize =
			concatOptions?.size ??
			(stripQuotes(getClassProperty(this.el, '--size', '')) || null);
		this.size =
			rawSize && ['sm', 'md', 'lg', 'xl', '2xl', 'full'].includes(rawSize)
				? (rawSize as 'sm' | 'md' | 'lg' | 'xl' | '2xl' | 'full')
				: null;
		this.width =
			concatOptions?.width ??
			(stripQuotes(getClassProperty(this.el, '--width', '')) || null);
		this.height =
			concatOptions?.height ??
			(stripQuotes(getClassProperty(this.el, '--height', '')) || null);
		this.autoHeight = stringToBoolean(
			concatOptions?.autoHeight !== undefined
				? String(concatOptions.autoHeight)
				: getClassProperty(this.el, '--auto-height', 'false') || 'false',
		);
		const parsedMin = parseInt(
			getClassProperty(this.el, '--auto-height-min', '200'),
			10,
		);
		this.autoHeightMin =
			concatOptions?.autoHeightMin ?? (isFinite(parsedMin) ? parsedMin : 200);
		this.initContainer = this.el?.parentElement || null;
		this.isCloseWhenClickInside = stringToBoolean(
			getClassProperty(this.el, '--close-when-click-inside', 'false') ||
				'false',
		);
		this.isTabAccessibilityLimited = stringToBoolean(
			getClassProperty(this.el, '--tab-accessibility-limited', 'true') ||
				'true',
		);
		this.isLayoutAffect = stringToBoolean(
			getClassProperty(this.el, '--is-layout-affect', 'false') || 'false',
		);
		this.hasAutofocus = stringToBoolean(
			getClassProperty(this.el, '--has-autofocus', 'true') || 'true',
		);
		this.hasDynamicZIndex = stringToBoolean(
			getClassProperty(this.el, '--has-dynamic-z-index', 'false') || 'false',
		);
		this.hasAbilityToCloseOnBackdropClick = stringToBoolean(
			this.el.getAttribute('data-hs-overlay-keyboard') || 'true',
		);
		this.isScrollInsideViewport =
			getClassProperty(this.el, '--overlay-scroll-behavior') ===
			'inside-viewport';
		this.onScrollInsideViewportClickListener = null;

		const autoCloseBreakpoint = getClassProperty(this.el, '--auto-close');
		const autoCloseEqualityType = getClassProperty(
			this.el,
			'--auto-close-equality-type',
		);
		const openedBreakpoint = getClassProperty(this.el, '--opened');

		this.autoClose =
			!isNaN(+autoCloseBreakpoint) && isFinite(+autoCloseBreakpoint)
				? +autoCloseBreakpoint
				: BREAKPOINTS[autoCloseBreakpoint] || null;
		this.autoCloseEqualityType =
			(autoCloseEqualityType as TOverlayOptionsAutoCloseEqualityType) ?? null;
		this.openedBreakpoint =
			(!isNaN(+openedBreakpoint) && isFinite(+openedBreakpoint)
				? +openedBreakpoint
				: BREAKPOINTS[openedBreakpoint]) || null;

		this.animationTarget =
			this?.el?.querySelector('.hs-overlay-animation-target') || this.el;

		this.initialZIndex = parseInt(getComputedStyle(this.el).zIndex, 10);

		this.onElementClickListener = [];
		this.onElementMinifierClickListener = [];

		this.initiallyOpened = this.isOpened();

		this.init();
	}

	private elementClick() {
		const payloadFn = () => {
			const payload = {
				el: this.el,
				isOpened: !!this.el.classList.contains('open'),
			};

			this.fireEvent('toggleClicked', payload);
			dispatch('toggleClicked.hs.overlay', this.el, payload);
		};

		if (this.el.classList.contains('opened')) this.close(false, payloadFn);
		else this.open(payloadFn);
	}

	private elementMinifierClick() {
		const payloadFn = () => {
			const payload = {
				el: this.el,
				isMinified: !!this.el.classList.contains('minified'),
			};

			this.fireEvent('toggleMinifierClicked', payload);
			dispatch('toggleMinifierClicked.hs.overlay', this.el, payload);
		};

		if (this.el.classList.contains('minified')) this.minify(false, payloadFn);
		else this.minify(true, payloadFn);
	}

	public minify(isMinified: boolean, cb: Function | null = null) {
		if (isMinified) {
			this.el.classList.add('minified');
			document.body.classList.add('hs-overlay-minified');

			if (cb) cb();
		} else {
			this.el.classList.remove('minified');
			document.body.classList.remove('hs-overlay-minified');

			if (cb) cb();
		}
	}

	private overlayClick(evt: Event) {
		if (
			(evt.target as HTMLElement).id &&
			(evt.target as HTMLElement).id === this.el.id &&
			// `#${(evt.target as HTMLElement).id}` === this.el.id &&
			this.isCloseWhenClickInside &&
			this.hasAbilityToCloseOnBackdropClick
		) {
			this.close();
		}
	}

	private backdropClick() {
		this.close();
	}

	private init() {
		this.createCollection(window.$hsOverlayCollection, this);

		if (this.isLayoutAffect && this.openedBreakpoint) {
			const instance = HSOverlay.getInstance(this.el, true);

			HSOverlay.setOpened(
				this.openedBreakpoint,
				instance as ICollectionItem<HSOverlay>,
			);
		}

		this.onOverlayClickListener = (evt) => this.overlayClick(evt);

		this.el.addEventListener('click', this.onOverlayClickListener);

		if (this.toggleButtons.length) this.buildToggleButtons(this.toggleButtons);

		if (this.toggleMinifierButtons.length) this.buildToggleMinifierButtons();

		// linkadmin v2.12 fix: 不依赖 Tailwind `hs-overlay-open:opacity-100` 自定义变体类
		// (Tailwind v4 Play CDN 不会自动加载 preline variants.css,变体类无法生成)
		// 用 inline style + MutationObserver 同步卡片 opacity,对所有 overlay 生效
		this.setupCardOpacityObserver();

		// linkadmin iframe-modal extension (v2.12): build iframe UI before accessibility
		// (so screen readers can register the title element)
		this.buildIframeContent();

		if (typeof window !== 'undefined') {
			if (!window.HSAccessibilityObserver) {
				window.HSAccessibilityObserver = new HSAccessibilityObserver();
			}
			this.setupAccessibility();
		}
	}

	private buildToggleButtons(buttons: HTMLElement[]) {
		buttons.forEach((el) => {
			if (this.el.classList.contains('opened')) el.ariaExpanded = 'true';
			else el.ariaExpanded = 'false';

			this.onElementClickListener.push({
				el,
				fn: () => this.elementClick(),
			});

			el.addEventListener(
				'click',
				this.onElementClickListener.find(
					(toggleButton) => toggleButton.el === el,
				).fn,
			);
		});
	}

	private buildToggleMinifierButtons() {
		this.toggleMinifierButtons.forEach((el) => {
			if (this.el.classList.contains('minified')) el.ariaExpanded = 'true';
			else el.ariaExpanded = 'false';

			this.onElementMinifierClickListener.push({
				el,
				fn: () => this.elementMinifierClick(),
			});

			el.addEventListener(
				'click',
				this.onElementMinifierClickListener.find(
					(minifierButton) => minifierButton.el === el,
				).fn,
			);
		});
	}

	private hideAuto() {
		const time = parseInt(getClassProperty(this.el, '--auto-hide', '0'));

		if (time) {
			this.autoHide = setTimeout(() => {
				this.close();
			}, time);
		}
	}

	private checkTimer() {
		if (this.autoHide) {
			clearTimeout(this.autoHide);

			this.autoHide = null;
		}
	}

	private buildBackdrop() {
		const overlayClasses = this.el.classList.value.split(' ');
		const overlayZIndex = parseInt(
			window.getComputedStyle(this.el).getPropertyValue('z-index'),
		);
		const backdropId =
			this.el.getAttribute('data-hs-overlay-backdrop-container') || false;
		this.backdrop = document.createElement('div');
		let backdropClasses = `${this.backdropClasses} ${this.backdropExtraClasses}`;
		const closeOnBackdrop =
			getClassProperty(this.el, '--overlay-backdrop', 'true') !== 'static';
		const disableBackdrop =
			getClassProperty(this.el, '--overlay-backdrop', 'true') === 'false';

		this.backdrop.id = `${this.el.id}-backdrop`;
		if ('style' in this.backdrop) {
			this.backdrop.style.zIndex = `${overlayZIndex - 1}`;
		}

		for (const value of overlayClasses) {
			if (
				value.startsWith('hs-overlay-backdrop-open:') ||
				value.includes(':hs-overlay-backdrop-open:')
			) {
				backdropClasses += ` ${value}`;
			}
		}

		if (disableBackdrop) return;

		if (backdropId) {
			this.backdrop = document
				.querySelector(backdropId)
				.cloneNode(true) as HTMLElement;
			this.backdrop.classList.remove('hidden');

			backdropClasses = `${(
				this.backdrop as HTMLElement
			).classList.toString()}`;
			this.backdrop.classList.value = '';
		}

		if (closeOnBackdrop) {
			this.onBackdropClickListener = () => this.backdropClick();

			this.backdrop.addEventListener(
				'click',
				this.onBackdropClickListener,
				true,
			);
		}

		this.backdrop.setAttribute('data-hs-overlay-backdrop-template', '');

		(this.backdropParent as HTMLElement).appendChild(this.backdrop);

		setTimeout(() => {
			this.backdrop.classList.value = backdropClasses;
		});
	}

	private destroyBackdrop() {
		const backdrop: HTMLElement = document.querySelector(
			`#${this.el.id}-backdrop`,
		);

		if (!backdrop) return;

		if (this.openNextOverlay) {
			backdrop.style.transitionDuration = `${
				parseFloat(
					window
						.getComputedStyle(backdrop)
						.transitionDuration.replace(/[^\d.-]/g, ''),
				) * 1.8
			}s`;
		}

		backdrop.classList.add('opacity-0');

		afterTransition(backdrop, () => {
			backdrop.remove();
		});
	}

	// ============================================================
	// linkadmin iframe-modal extension (v2.12)
	// 当 iframeUrl 设置时,自动构建标题栏 + iframe 容器 + 应用 size/width/height 样式
	// 保持 preline 风格:用户用 CSS 修饰符 [--iframe-url:...] / [--size:lg] 等声明式配置,
	// 插件自动构建 DOM + 接入 autoHeight 监听
	// ============================================================

	private setupCardOpacityObserver() {
		// v2.12 fix: 不依赖 Tailwind `hs-overlay-open:opacity-100` 自定义变体类
		// (Tailwind v4 Play CDN 不会自动加载 preline variants.css,变体类无法生成)
		// 改为 inline style + MutationObserver 同步卡片 opacity,对所有 overlay 生效
		const card = this.el.firstElementChild as HTMLElement | null;
		if (!card) return;

		card.style.opacity = '0';
		card.style.transition = 'opacity 200ms ease-out';

		this.cardOpacityObserver = new MutationObserver(() => {
			if (this.el.classList.contains('open')) {
				card.style.opacity = '1';
			} else {
				card.style.opacity = '0';
			}
		});
		this.cardOpacityObserver.observe(this.el, {
			attributes: true,
			attributeFilter: ['class'],
		});
	}

	private buildIframeContent() {
		if (!this.iframeUrl) return;

		const card = this.el.firstElementChild as HTMLElement | null;
		if (!card) return;

		// 应用 size / width 到卡片(覆盖 Tailwind sm:max-w-* 静态类)
		const maxWidth = this.computeMaxWidth();
		if (maxWidth) {
			card.style.maxWidth = maxWidth;
			if (!card.style.width) card.style.width = '100%';
			if (!card.style.margin) card.style.margin = '1.5rem auto';
		}

		// 标题栏:用户可通过 [data-hs-iframe-header] 自定义,否则插件注入一个默认的
		let header = card.querySelector<HTMLElement>('[data-hs-iframe-header]');
		if (!header && this.modalTitle) {
			header = document.createElement('div');
			header.setAttribute('data-hs-iframe-header', '');
			header.style.cssText =
				'display: flex; justify-content: space-between; align-items: center; padding: 0.75rem 1rem; border-bottom: 1px solid rgb(226 232 240); flex-shrink: 0;';
			header.innerHTML = `
				<h3 style="font-weight: 700; color: rgb(15 23 42); margin: 0; font-size: 1rem;">${this.escapeHtml(this.modalTitle)}</h3>
				<button type="button" data-hs-overlay="#${this.el.id}" aria-label="Close"
						style="width: 2rem; height: 2rem; display: inline-flex; justify-content: center; align-items: center; border-radius: 0.5rem; color: rgb(100 116 139); background: transparent; border: 0; cursor: pointer;">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y1="18"/>
					</svg>
				</button>
			`;
			card.insertBefore(header, card.firstChild);
		}

		// iframe 容器:用户可通过 [data-hs-iframe-body] 指定,否则用 card 自身
		let body = card.querySelector<HTMLElement>('[data-hs-iframe-body]');
		if (!body) {
			body = document.createElement('div');
			body.setAttribute('data-hs-iframe-body', '');
			body.style.cssText = 'flex: 1 1 auto; overflow: auto; min-height: 400px;';
			card.appendChild(body);
		}

		// iframe 元素
		const iframe = document.createElement('iframe');
		iframe.src = this.iframeUrl;
		iframe.title = this.iframeTitle || this.modalTitle || 'modal';
		iframe.style.cssText = this.computeIframeStyle();
		body.appendChild(iframe);
		this.iframeEl = iframe;

		// 加载完成 → 启动 autoHeight 监听(如果启用)
		iframe.addEventListener('load', () => {
			if (this.autoHeight) this.enableAutoHeight();
		});
	}

	private computeMaxWidth(): string | null {
		// width 精确值(Npx / N%)优先于 size 预设
		const explicit = this.normalizeDim(this.width);
		if (explicit) return explicit;
		if (this.size) {
			const preset: Record<string, string> = {
				sm: '24rem',
				md: '32rem',
				lg: '48rem',
				xl: '64rem',
				'2xl': '72rem',
				full: '100%',
			};
			return preset[this.size] || null;
		}
		return null;
	}

	private computeIframeStyle(): string {
		const explicit = this.normalizeDim(this.height);
		const base = 'width: 100%; background: #fff; border: 0; display: block;';
		if (!explicit || explicit === 'auto') {
			return base + ' min-height: 400px;';
		}
		if (explicit.endsWith('%')) {
			// iframe 没有百分比高度概念 → 转 vh 占视口高度
			const vh = parseFloat(explicit);
			return base + ` height: ${vh}vh;`;
		}
		return base + ` height: ${explicit};`;
	}

	private normalizeDim(
		value: string | number | null | undefined,
	): string | null {
		if (value === undefined || value === null || value === '') return null;
		if (value === 'auto') return 'auto';
		if (typeof value === 'number') {
			return isFinite(value) && value > 0 ? `${value}px` : null;
		}
		const m = String(value)
			.trim()
			.match(/^(\d+(?:\.\d+)?)(px|%)$/);
		return m ? String(value).trim() : null;
	}

	private escapeHtml(s: string): string {
		return String(s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	private enableAutoHeight() {
		if (!this.iframeEl || !this.autoHeight) return;
		const iframe = this.iframeEl;
		const min = this.autoHeightMin;
		let timer: ReturnType<typeof setTimeout> | null = null;

		const fit = () => {
			try {
				const doc = iframe.contentDocument;
				if (!doc) return;
				const body = doc.body;
				const html = doc.documentElement;
				if (!body || !html) return;
				const h = Math.max(
					body.scrollHeight,
					body.offsetHeight,
					html.scrollHeight,
					html.offsetHeight,
					body.clientHeight,
				);
				iframe.style.height = Math.max(min, h) + 'px';
			} catch (e) {
				// 跨源 SecurityError → 静默回退(保留默认 auto 高度)
			}
		};

		// 初次 + 延迟两次:覆盖字体/图片加载
		fit();
		setTimeout(fit, 50);
		setTimeout(fit, 250);

		// 外层 window resize(横竖屏 / DevTools)—— 不监听 iframe wrapper 防死循环
		this.autoHeightResizeHandler = () => {
			if (timer) clearTimeout(timer);
			timer = setTimeout(fit, 100);
		};
		window.addEventListener('resize', this.autoHeightResizeHandler);

		// iframe DOM 变化(fetch 渲染 / 表单校验 / 折叠面板)
		try {
			const doc = iframe.contentDocument;
			if (doc?.body) {
				this.autoHeightObserver = new MutationObserver(() => {
					if (timer) clearTimeout(timer);
					timer = setTimeout(fit, 100);
				});
				this.autoHeightObserver.observe(doc.body, {
					childList: true,
					subtree: true,
					attributes: true,
					attributeFilter: ['class', 'style', 'hidden', 'open', 'value'],
				});
			}
		} catch (e) {
			// 跨源:监听跳过,仅靠 load 时一次性 fit
		}
	}

	private disableAutoHeight() {
		if (this.autoHeightResizeHandler) {
			window.removeEventListener('resize', this.autoHeightResizeHandler);
			this.autoHeightResizeHandler = null;
		}
		if (this.autoHeightObserver) {
			this.autoHeightObserver.disconnect();
			this.autoHeightObserver = null;
		}
		if (this.autoHeightTimer) {
			clearTimeout(this.autoHeightTimer);
			this.autoHeightTimer = null;
		}
	}

	private focusElement() {
		const input: HTMLInputElement = this.el.querySelector('[autofocus]');

		if (!input) return false;
		else input.focus();
	}

	private getBodyCurrentScrollbarSize(): number {
		return Math.max(
			window.innerWidth - document.documentElement.clientWidth,
			0,
		);
	}

	private collectToggleParameters(buttons: HTMLElement[]) {
		let toggleData = {};

		buttons.forEach((el) => {
			const data = el.getAttribute('data-hs-overlay-options');
			const dataOptions: IOverlayOptions = data ? JSON.parse(data) : {};
			toggleData = {
				...toggleData,
				...dataOptions,
			};
		});

		return toggleData;
	}

	private isElementVisible(): boolean {
		const style = window.getComputedStyle(this.el);

		if (
			style.display === 'none' ||
			style.visibility === 'hidden' ||
			style.opacity === '0'
		) {
			return false;
		}

		const rect = this.el.getBoundingClientRect();

		if (rect.width === 0 || rect.height === 0) {
			return false;
		}

		let parent = this.el.parentElement;

		while (parent) {
			const parentStyle = window.getComputedStyle(parent);

			if (
				parentStyle.display === 'none' ||
				parentStyle.visibility === 'hidden' ||
				parentStyle.opacity === '0'
			) {
				return false;
			}

			parent = parent.parentElement;
		}

		return true;
	}

	private isOpened(): boolean {
		return (
			this.el.classList.contains('open') &&
			!this.el.classList.contains(this.hiddenClass)
		);
	}

	// Public methods
	public open(cb: Function | null = null) {
		if (!window.$hsOverlayCollection) {
			window.$hsOverlayCollection = [];
		}

		if (this.el.classList.contains('minified')) {
			this.minify(false);
		}

		if (this.hasDynamicZIndex) {
			if (HSOverlay.currentZIndex < this.initialZIndex) {
				HSOverlay.currentZIndex = this.initialZIndex;
			}

			HSOverlay.currentZIndex++;
			this.el.style.zIndex = `${HSOverlay.currentZIndex}`;
		}

		const openedOverlays = document.querySelectorAll('.hs-overlay.open');
		const currentlyOpened = window.$hsOverlayCollection.find(
			(el) =>
				Array.from(openedOverlays).includes(el.element.el) &&
				!el.element.isLayoutAffect,
		);
		const toggles = document.querySelectorAll(
			`[data-hs-overlay="#${this.el.id}"]`,
		);
		const disabledScroll =
			getClassProperty(this.el, '--body-scroll', 'false') !== 'true';

		this.lastFocusedToggle = document.activeElement as HTMLElement;

		if (this.isClosePrev && currentlyOpened) {
			this.openNextOverlay = true;

			return currentlyOpened.element.close().then(() => {
				this.open();

				this.openNextOverlay = false;
			});
		}

		if (disabledScroll) {
			if (this.emulateScrollbarSpace) {
				document.body.style.paddingRight = `${this.getBodyCurrentScrollbarSize()}px`;
			}

			document.body.style.overflow = 'hidden';
		}

		this.buildBackdrop();
		this.checkTimer();
		this.hideAuto();

		toggles.forEach((toggle) => {
			if (toggle.ariaExpanded) toggle.ariaExpanded = 'true';
		});
		this.el.classList.remove(this.hiddenClass);
		this.el.setAttribute('aria-overlay', 'true');
		this.el.setAttribute('tabindex', '-1');

		const openFn = () => {
			if (this.el.classList.contains('opened')) return false;

			this.el.classList.add('open', 'opened');
			if (this.isLayoutAffect) {
				document.body.classList.add('hs-overlay-body-open');
			}

			if (!this.initiallyOpened && this.hasAutofocus) {
				this.el.focus({ preventScroll: true });

				this.el.style.outline = 'none';
			}
			this.initiallyOpened = false;

			this.fireEvent('open', this.el);
			dispatch('open.hs.overlay', this.el, this.el);

			if (window.HSAccessibilityObserver && this.accessibilityComponent) {
				window.HSAccessibilityObserver.updateComponentState(
					this.accessibilityComponent,
					true,
				);
			}

			if (this.hasAutofocus) this.focusElement();

			if (typeof cb === 'function') cb();

			if (this.isScrollInsideViewport) {
				this.el.style.pointerEvents = 'auto';
				this.onScrollInsideViewportClickListener = (e: MouseEvent) => {
					if (e.target === this.el && this.hasAbilityToCloseOnBackdropClick) {
						this.close();
					}
				};
				this.el.addEventListener(
					'click',
					this.onScrollInsideViewportClickListener,
				);
			}

			if (this.isElementVisible()) HSOverlay.openedItemsQty++;
		};

		if (this.isToggleClassesImmediately) openFn();
		else setTimeout(openFn, 50);
	}

	public close(forceClose = false, cb: Function | null = null) {
		if (!window.$hsOverlayCollection) {
			window.$hsOverlayCollection = [];
		}

		if (this.isElementVisible()) {
			HSOverlay.openedItemsQty =
				HSOverlay.openedItemsQty <= 0 ? 0 : HSOverlay.openedItemsQty - 1;
		}

		if (HSOverlay.openedItemsQty === 0 && this.isLayoutAffect) {
			document.body.classList.remove('hs-overlay-body-open');
		}

		// linkadmin iframe-modal extension (v2.12): stop auto-height listener when closing
		this.disableAutoHeight();

		const closeFn = (_cb: Function) => {
			if (this.el.classList.contains('open')) return false;
			const toggles = document.querySelectorAll(
				`[data-hs-overlay="#${this.el.id}"]`,
			);

			toggles.forEach((toggle) => {
				if (toggle.ariaExpanded) toggle.ariaExpanded = 'false';
			});
			this.el.classList.add(this.hiddenClass);
			if (this.hasDynamicZIndex) this.el.style.zIndex = '';

			this.destroyBackdrop();

			this.fireEvent('close', this.el);
			dispatch('close.hs.overlay', this.el, this.el);

			if (window.HSAccessibilityObserver && this.accessibilityComponent) {
				window.HSAccessibilityObserver.updateComponentState(
					this.accessibilityComponent,
					false,
				);
			}

			const hasOpenedOverlays = window.$hsOverlayCollection.some(
				(overlay) =>
					overlay.element.el.classList.contains('opened') &&
					!overlay.element.isLayoutAffect,
			);

			if (!hasOpenedOverlays) {
				document.body.style.overflow = '';
				if (this.emulateScrollbarSpace) document.body.style.paddingRight = '';
			}

			if (this.lastFocusedToggle) {
				this.lastFocusedToggle.focus();
				this.lastFocusedToggle = null;
			}

			_cb(this.el);
			if (typeof cb === 'function') cb();

			if (HSOverlay.openedItemsQty === 0) {
				if (!this.isLayoutAffect) {
					const hasLayoutAffectOverlays = window.$hsOverlayCollection.some(
						(overlay) =>
							overlay.element.isLayoutAffect &&
							overlay.element.el.classList.contains('opened'),
					);

					if (!hasLayoutAffectOverlays) {
						document.body.classList.remove('hs-overlay-body-open');
					}
				}

				if (this.hasDynamicZIndex) HSOverlay.currentZIndex = 0;
			}
		};

		return new Promise((resolve) => {
			this.el.classList.remove('open', 'opened');
			this.el.removeAttribute('aria-overlay');
			this.el.removeAttribute('tabindex');

			this.el.style.outline = '';

			if (this.isScrollInsideViewport) {
				this.el.style.pointerEvents = '';

				if (this.onScrollInsideViewportClickListener) {
					this.el.removeEventListener(
						'click',
						this.onScrollInsideViewportClickListener,
					);

					this.onScrollInsideViewportClickListener = null;
				}
			}

			if (forceClose || this.isToggleClassesImmediately) closeFn(resolve);
			else afterTransition(this.animationTarget, () => closeFn(resolve));
		});
	}

	public updateToggles() {
		const found = Array.from(
			document.querySelectorAll<HTMLElement>(
				`[data-hs-overlay="#${this.el.id}"]`,
			),
		);
		const newButtons = found.filter((btn) => !this.toggleButtons.includes(btn));

		if (newButtons.length) {
			this.toggleButtons.push(...newButtons);
			this.buildToggleButtons(newButtons);
		}

		this.toggleButtons = this.toggleButtons.filter((btn) => {
			if (document.contains(btn)) return true;

			const listener = this.onElementClickListener?.find(
				(lst) => lst.el === btn,
			);
			if (listener) btn.removeEventListener('click', listener.fn as () => void);

			return false;
		});
	}

	public destroy() {
		if (!window.$hsOverlayCollection) return;

		// Remove classes
		this.el.classList.remove('open', 'opened', this.hiddenClass);
		if (this.isLayoutAffect) {
			document.body.classList.remove('hs-overlay-body-open');
		}

		// Remove listeners
		this.el.removeEventListener('click', this.onOverlayClickListener);
		if (this.onElementClickListener.length) {
			this.onElementClickListener.forEach(({ el, fn }) => {
				el.removeEventListener('click', fn);
			});
			this.onElementClickListener = null;
		}
		if (this.backdrop) {
			this.backdrop.removeEventListener('click', this.onBackdropClickListener);
		}

		if (this.backdrop) {
			this.backdrop.remove();
			this.backdrop = null;
		}

		if (this.onScrollInsideViewportClickListener) {
			this.el.removeEventListener(
				'click',
				this.onScrollInsideViewportClickListener,
			);

			this.onScrollInsideViewportClickListener = null;
		}

		// linkadmin iframe-modal extension (v2.12): clean up autoHeight + iframe + card observer
		this.disableAutoHeight();
		if (this.cardOpacityObserver) {
			this.cardOpacityObserver.disconnect();
			this.cardOpacityObserver = null;
		}
		if (this.iframeEl) {
			this.iframeEl.remove();
			this.iframeEl = null;
		}

		window.$hsOverlayCollection = window.$hsOverlayCollection.filter(
			({ element }) => element.el !== this.el,
		);
	}

	// Static methods
	private static findInCollection(
		target: HSOverlay | HTMLElement | string,
	): ICollectionItem<HSOverlay> | null {
		if (!window.$hsOverlayCollection) return null;

		return (
			window.$hsOverlayCollection.find((el) => {
				if (target instanceof HSOverlay) return el.element.el === target.el;
				else if (typeof target === 'string') {
					return el.element.el === document.querySelector(target);
				} else return el.element.el === target;
			}) || null
		);
	}

	static getInstance(target: HTMLElement | string, isInstance?: boolean) {
		// Backward compatibility
		const _temp =
			typeof target === 'string' ? document.querySelector(target) : target;
		const _target = _temp?.getAttribute('data-hs-overlay')
			? _temp.getAttribute('data-hs-overlay')
			: target;

		const elInCollection = window.$hsOverlayCollection.find(
			(el) =>
				el.element.el ===
					(typeof _target === 'string'
						? document.querySelector(_target)
						: _target) ||
				el.element.el ===
					(typeof _target === 'string'
						? document.querySelector(_target)
						: _target),
		);

		return elInCollection
			? isInstance
				? elInCollection
				: elInCollection.element.el
			: null;
	}

	static autoInit() {
		if (!window.$hsOverlayCollection) {
			window.$hsOverlayCollection = [];
		}

		if (window.$hsOverlayCollection) {
			window.$hsOverlayCollection = window.$hsOverlayCollection.filter(
				({ element }) => document.contains(element.el),
			);
		}

		HSOverlay.openedItemsQty = window.$hsOverlayCollection.filter(
			({ element }) => element.el.classList.contains('opened'),
		).length;

		document
			.querySelectorAll('.hs-overlay:not(.--prevent-on-load-init)')
			.forEach((el: HTMLElement) => {
				if (
					!window.$hsOverlayCollection.find(
						(elC) => (elC?.element?.el as HTMLElement) === el,
					)
				) {
					new HSOverlay(el);
				}
			});

		window.$hsOverlayCollection.forEach(({ element }) => {
			element.updateToggles();
		});
	}

	static open(target: HSOverlay | HTMLElement | string) {
		const instance = HSOverlay.findInCollection(target);

		if (
			instance &&
			instance.element.el.classList.contains(instance.element.hiddenClass)
		)
			instance.element.open();
	}

	static close(target: HSOverlay | HTMLElement | string) {
		const instance = HSOverlay.findInCollection(target);

		if (
			instance &&
			!instance.element.el.classList.contains(instance.element.hiddenClass)
		)
			instance.element.close();
	}

	static minify(target: HSOverlay | HTMLElement | string, isMinified: boolean) {
		const instance = HSOverlay.findInCollection(target);

		if (instance) {
			instance.element.minify(isMinified);
		}
	}

	static setOpened(breakpoint: number, el: ICollectionItem<HSOverlay>) {
		if (document.body.clientWidth >= breakpoint) {
			if (el.element.el.classList.contains('minified')) {
				el.element.minify(false);
			}

			document.body.classList.add('hs-overlay-body-open');

			el.element.open();
		} else el.element.close(true);
	}

	// Accessibility methods
	private moveFocusWithinOverlay(
		evt: KeyboardEvent,
		direction: 'next' | 'prev',
	): void {
		if (!this.isOpened() || !this.isTabAccessibilityLimited) return;

		const focusableElements = Array.from(
			this.el.querySelectorAll<HTMLElement>(
				'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
			),
		).filter(
			(el) => !el.hidden && window.getComputedStyle(el).display !== 'none',
		);

		if (focusableElements.length === 0) return;

		const focusedElement = this.el.querySelector(':focus');
		const currentIndex = focusedElement
			? focusableElements.indexOf(focusedElement as HTMLElement)
			: -1;

		if (direction === 'prev') {
			if (currentIndex <= 0) {
				focusableElements[focusableElements.length - 1].focus();
			} else {
				focusableElements[currentIndex - 1].focus();
			}
		} else {
			if (currentIndex === focusableElements.length - 1) {
				focusableElements[0].focus();
			} else {
				focusableElements[currentIndex + 1].focus();
			}
		}

		evt.preventDefault();
	}

	private setupAccessibility(): void {
		this.accessibilityComponent =
			window.HSAccessibilityObserver.registerComponent(
				this.el,
				{
					onEnter: () => {
						if (!this.isOpened()) this.open();
					},
					onEsc: () => {
						if (this.isOpened() && this.hasAbilityToCloseOnBackdropClick) {
							this.close();
						}
					},
					onTab: (evt: KeyboardEvent) =>
						this.moveFocusWithinOverlay(evt, 'next'),
					onShiftTab: (evt: KeyboardEvent) =>
						this.moveFocusWithinOverlay(evt, 'prev'),
				},
				this.isOpened(),
				'Overlay',
				'.hs-overlay',
			);

		this.toggleButtons.forEach((toggleButton) => {
			window.HSAccessibilityObserver.registerComponent(
				toggleButton,
				{
					onEnter: () => {
						if (!this.isOpened()) this.open();
						else this.close();
					},
					onEsc: () => {
						if (this.isOpened() && this.hasAbilityToCloseOnBackdropClick) {
							this.close();
						}
					},
				},
				this.isOpened(),
				'Overlay Toggle',
				`[data-hs-overlay="#${this.el.id}"]`,
			);
		});
	}

	// Backward compatibility
	static on(
		evt: string,
		target: HSOverlay | HTMLElement | string,
		cb: Function,
	) {
		const instance = HSOverlay.findInCollection(target);

		if (instance) instance.element.events[evt] = cb;
	}
}

export default HSOverlay;
