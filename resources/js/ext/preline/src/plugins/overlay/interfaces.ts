export interface IOverlayOptions {
	hiddenClass?: string | null;
	emulateScrollbarSpace?: boolean;
	isClosePrev?: boolean;
	backdropClasses?: string | null;
	backdropParent?: string | HTMLElement | Document;
	backdropExtraClasses?: string | null;
	moveOverlayToBody?: number | null;
	isToggleClassesImmediately?: boolean;

	// linkadmin iframe-modal extension (v2.12)
	iframeUrl?: string | null;
	iframeTitle?: string | null;
	modalTitle?: string | null;
	size?: 'sm' | 'md' | 'lg' | 'xl' | '2xl' | 'full' | null;
	width?: string | null;
	height?: string | null;
	autoHeight?: boolean;
	autoHeightMin?: number;
}

export interface IOverlay {
	options?: IOverlayOptions;

	open(cb: Function | null): void;
	close(forceClose: boolean, cb: Function | null): void;
	destroy(): void;
}
