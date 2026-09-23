/**
 * GitHub README Block
 */

(function () {
	'use strict';

	var el = wp.element.createElement;

	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useMemo = wp.element.useMemo;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var BlockControls = wp.blockEditor.BlockControls;
	var TextareaControl = wp.components.TextareaControl;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;
	var Button = wp.components.Button;
	var Notice = wp.components.Notice;
	var Spinner = wp.components.Spinner;
	var ToolbarGroup = wp.components.ToolbarGroup;
	var ToolbarButton = wp.components.ToolbarButton;
	var __ = wp.i18n.__;

	/**
	 * GitHub SVG icon (used in block inserter).
	 */
	var githubIcon = el(
		'svg',
		{
			width: 24,
			height: 24,
			viewBox: '0 0 24 24',
			xmlns: 'http://www.w3.org/2000/svg',
			'aria-hidden': true,
			focusable: false,
		},
		el('path', {
			d: 'M12 .297c-6.63 0-12 5.373-12 12 0 5.303 3.438 9.8 8.205 11.385.6.113.82-.258.82-.577 0-.285-.01-1.04-.015-2.04-3.338.724-4.042-1.61-4.042-1.61C4.422 18.07 3.633 17.7 3.633 17.7c-1.087-.744.084-.729.084-.729 1.205.084 1.838 1.236 1.838 1.236 1.07 1.835 2.809 1.305 3.495.998.108-.776.417-1.305.76-1.605-2.665-.3-5.466-1.332-5.466-5.93 0-1.31.465-2.38 1.235-3.22-.135-.303-.54-1.523.105-3.176 0 0 1.005-.322 3.3 1.23.96-.267 1.98-.399 3-.405 1.02.006 2.04.138 3 .405 2.28-1.552 3.285-1.23 3.285-1.23.645 1.653.24 2.873.12 3.176.765.84 1.23 1.91 1.23 3.22 0 4.61-2.805 5.625-5.475 5.92.42.36.81 1.096.81 2.22 0 1.606-.015 2.896-.015 3.286 0 .315.21.69.825.57C20.565 22.092 24 17.592 24 12.297c0-6.627-5.373-12-12-12',
		})
	);

	/**
	 * Normalize repository input into `owner/repo` format.
	 *
	 * Accepts:
	 * - owner/repo
	 * - https://github.com/owner/repo
	 * - github.com/owner/repo
	 * - ...and strips trailing `.git` and slashes.
	 */
	function normalizeRepo(input) {
		var v = String(input || '').trim();
		v = v.replace(/^https?:\/\//i, '')
			.replace(/^www\./i, '')
			.replace(/^github\.com\//i, '')
			.replace(/\.git$/i, '')
			.replace(/\/+$/g, '');
		var p = v.split('/');
		return p.length >= 2 ? p[0] + '/' + p[1] : v;
	}

	/**
	 * Validate normalized repo format.
	 */
	function isValidRepo(repo) {
		return /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(String(repo || ''));
	}

	/**
	 * Check whether CDN globals are present (marked + DOMPurify).
	 */
	function cdnReady() {
		return window.marked && window.DOMPurify;
	}

	/**
	 * Convert Markdown to sanitized HTML for editor preview.
	 *
	 * - Strips raw HTML tokens in markdown by overriding the `html()` renderer.
	 * - Sanitizes output through DOMPurify.
	 * - Rewrites relative links to GitHub `blob` URLs for the selected repo/ref.
	 * - Rewrites relative images to GitHub `raw` URLs for the selected repo/ref.
	 */
	function buildPreview(markdown, repo, ref) {
		if (!cdnReady()) return '';

		var renderer = new window.marked.Renderer();
		renderer.html = function () { return ''; };

		var html = window.marked.parse(markdown || '', {
			gfm: true,
			headerIds: false,
			mangle: false,
			renderer: renderer,
		});

		if (repo) {
			var r = ref || 'main';
			var blob = 'https://github.com/' + repo + '/blob/' + r + '/';
			var raw = 'https://raw.githubusercontent.com/' + repo + '/' + r + '/';

			/**
			 * Replace callback for rewriting relative anchor hrefs.
			 */
			var rewriteAnchorHref = function (m, pre, href, post) {
				if (/^(https?:|mailto:|#|\/\/)/i.test(href)) return m;
				return '<a' + pre + 'href="' + blob + href.replace(/^\.?\//, '') + '"' + post + '>';
			};

			/**
			 * Replace callback for rewriting relative image srcs.
			 */
			var rewriteImageSrc = function (m, pre, src, post) {
				if (/^(https?:|\/\/)/i.test(src)) return m;
				return '<img' + pre + 'src="' + raw + src.replace(/^\.?\//, '') + '"' + post + '>';
			};

			html = html.replace(/<a([^>]+)href="([^"]+)"([^>]*)>/gi, rewriteAnchorHref);
			html = html.replace(/<img([^>]+)src="([^"]+)"([^>]*)>/gi, rewriteImageSrc);
		}

		return window.DOMPurify.sanitize(html, { USE_PROFILES: { html: true } });
	}

	registerBlockType('github/readme', {
		title: __('GitHub README', 'github-readme-block'),
		icon: githubIcon,
		category: 'widgets',
		apiVersion: 3,

		attributes: {
			repo: { type: 'string' },
			ref: { type: 'string' },
			markdown: { type: 'string' },
			showHeading: { type: 'boolean', default: false },
		},

		/**
		 * Editor component for the block.
		 */
		edit: function (props) {
			var a = props.attributes;
			var setA = props.setAttributes;
			var blockProps = useBlockProps({ className: 'grb-block-shell' });
			var modeState = useState(a.markdown ? 'preview' : 'edit');
			var mode = modeState[0];
			var setMode = modeState[1];
			var loadingState = useState(false);
			var loading = loadingState[0];
			var setLoading = loadingState[1];
			var errorState = useState(null);
			var error = errorState[0];
			var setError = errorState[1];
			var successState = useState(null);
			var success = successState[0];
			var setSuccess = successState[1];
			var successVisibleState = useState(false);
			var successVisible = successVisibleState[0];
			var setSuccessVisible = successVisibleState[1];
			var lastFetchedState = useState(null);
			var lastFetched = lastFetchedState[0];
			var setLastFetched = lastFetchedState[1];

			// Debounced markdown — preview rebuilds only after typing pauses.
			var debouncedMdState = useState(a.markdown || '');
			var debouncedMd = debouncedMdState[0];
			var setDebouncedMd = debouncedMdState[1];

			useEffect(function () {
				var t = setTimeout(function () {
					setDebouncedMd(a.markdown || '');
				}, 300);
				return function () { clearTimeout(t); };
			}, [a.markdown]);

			useEffect(function () {
				if (!success) return;
				setSuccessVisible(true);

				var t1 = setTimeout(function () { setSuccessVisible(false); }, 2000);
				var t2 = setTimeout(function () { setSuccess(null); }, 2300);

				return function () {
					clearTimeout(t1);
					clearTimeout(t2);
				};
			}, [success]);

			var previewHtml = useMemo(function () {
				return mode === 'preview'
					? buildPreview(debouncedMd, a.repo, a.ref)
					: '';
			}, [mode, debouncedMd, a.repo, a.ref]);

			/**
			 * Fetch README markdown from the REST endpoint.
			 */
			function fetchReadme(force) {
				var repo = normalizeRepo(a.repo);

				if (!isValidRepo(repo)) {
					setError(__('Enter a valid owner/repo.', 'github-readme-block'));
					return;
				}

				if (force && !window.confirm(__('Re-fetch README from GitHub?', 'github-readme-block'))) {
					return;
				}

				setLoading(true);
				setError(null);

				var data = { repo: repo, ref: a.ref || '' };
				if (force) data.refresh = Date.now();

				wp.apiFetch({
					path: '/' + GRB_SETTINGS.restNamespace + '/fetch',
					method: 'POST',
					data: data,
				})
					.then(function (res) {
						setA({ repo: res.repo, ref: res.ref || '', markdown: res.markdown });
						setLastFetched(Date.now());
						setSuccess(force ? __('README refreshed.', 'github-readme-block') : __('README fetched.', 'github-readme-block'));
						setMode('preview');
					})
					.catch(function (e) {
						setError(e.message || __('Fetch failed.', 'github-readme-block'));
					})
					.finally(function () {
						setLoading(false);
					});
			}

			/* Toolbar */
			var toolbar = el(
				BlockControls,
				null,
				el(
					ToolbarGroup,
					null,
					el(ToolbarButton, {
						icon: 'download',
						label: __('Fetch', 'github-readme-block'),
						onClick: function () { fetchReadme(false); },
						disabled: loading || !isValidRepo(normalizeRepo(a.repo)),
					}),
					el(ToolbarButton, {
						icon: 'update',
						label: __('Refresh', 'github-readme-block'),
						onClick: function () { fetchReadme(true); },
						disabled: loading || !isValidRepo(normalizeRepo(a.repo)),
					}),
					el(ToolbarButton, {
						icon: mode === 'edit' ? 'visibility' : 'edit',
						label: mode === 'edit' ? __('Preview', 'github-readme-block') : __('Edit', 'github-readme-block'),
						onClick: function () { setMode(mode === 'edit' ? 'preview' : 'edit'); },
					})
				)
			);

			/* Sidebar */
			var inspector = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __('GitHub README', 'github-readme-block'), initialOpen: true },
					el(TextControl, {
						label: __('Repository', 'github-readme-block'),
						value: a.repo || '',
						onChange: function (v) { setA({ repo: v }); },
					}),
					el(TextControl, {
						label: __('Ref (optional)', 'github-readme-block'),
						value: a.ref || '',
						onChange: function (v) { setA({ ref: v }); },
					}),
					el(ToggleControl, {
						label: __('Show heading (repo link)', 'github-readme-block'),
						checked: !!a.showHeading,
						onChange: function (v) { setA({ showHeading: !!v }); },
					}),
					el(
						'div',
						{ className: 'grb-actions' },
						el(Button, {
							variant: 'primary',
							disabled: loading || !isValidRepo(normalizeRepo(a.repo)),
							onClick: function () { fetchReadme(false); },
						}, __('Fetch', 'github-readme-block')),
						el(Button, {
							variant: 'secondary',
							disabled: loading || !isValidRepo(normalizeRepo(a.repo)),
							onClick: function () { fetchReadme(true); },
							style: { marginLeft: '8px' },
						}, __('Refresh', 'github-readme-block'))
					),
					lastFetched
						? el('div', { className: 'grb-timestamp' },
							__('Last fetched:', 'github-readme-block') + ' ' + new Date(lastFetched).toLocaleString()
						  )
						: null
				)
			);

			/* Body */
			var body = [];

			if (success) {
				body.push(
					el('div',
						{ className: 'grb-success-notice ' + (successVisible ? 'is-visible' : 'is-fading') },
						el(Notice, { status: 'success', isDismissible: false }, success)
					)
				);
			}

			if (error) {
				body.push(el(Notice, {
					status: 'error',
					isDismissible: true,
					onRemove: function () { setError(null); },
				}, error));
			}

			if (loading) {
				body.push(el('div', { className: 'grb-loading' }, el(Spinner)));
			}

			if (a.showHeading && a.repo) {
				body.push(
					el('div', { className: 'grb-block-meta' },
						el('a', {
							href: 'https://github.com/' + a.repo,
							target: '_blank',
							rel: 'noopener noreferrer',
						}, a.repo)
					)
				);
			}

			if (lastFetched) {
				body.push(
					el('div', { className: 'grb-last-fetched-inline' },
						__('Last fetched:', 'github-readme-block') + ' ' + new Date(lastFetched).toLocaleString()
					)
				);
			}

			if (mode === 'edit') {
				body.push(el(TextareaControl, {
					value: a.markdown || '',
					onChange: function (v) { setA({ markdown: v }); },
					placeholder: __('Paste or edit Markdown…', 'github-readme-block'),
				}));
			} else if (previewHtml) {
				body.push(el('div', {
					className: 'grb-preview',
					onClick: function () { setMode('edit'); },
					dangerouslySetInnerHTML: { __html: previewHtml },
				}));
			}

			return el(Fragment, null, toolbar, inspector, el('div', blockProps, body));
		},

		/**
		 * Dynamic block: saved markup is generated server-side.
		 */
		save: function () {
			return null;
		},
	});
})();
