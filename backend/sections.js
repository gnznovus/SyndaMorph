'use strict';

/**
 * Browser-side extraction. Standalone on purpose: Playwright can serialize this
 * function to page.evaluate(), while tests exercise the same implementation.
 */
function extractSections({ maxSections = 60, maxHtml = 2 * 1024 * 1024, inventoryOnly = false, includeRequiredRoots = false, compactLabels = [] } = {}) {
    const ignored = new Set(['SCRIPT', 'STYLE', 'LINK', 'META', 'TITLE', 'HEAD', 'HELMET', 'NOSCRIPT', 'TEMPLATE', 'SVG', 'IFRAME', 'OBJECT', 'EMBED']);
    const structural = new Set(['SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'ASIDE']);
    const visible = (el) => {
        if (!el || el.nodeType !== 1 || ignored.has(el.tagName)) return false;
        const style = getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse') return false;
        const rect = el.getBoundingClientRect();
        return rect.width > 2 && rect.height > 2;
    };
    const rectFor = (el) => {
        const own = el.getBoundingClientRect();
        if (own.width > 2 && own.height > 2) return own;
        // display:contents and custom layout wrappers have zero-sized own boxes.
        const children = [...el.querySelectorAll('*')].filter(visible).slice(0, 200);
        if (!children.length) return own;
        const x = Math.min(...children.map((child) => child.getBoundingClientRect().left));
        const y = Math.min(...children.map((child) => child.getBoundingClientRect().top));
        const right = Math.max(...children.map((child) => child.getBoundingClientRect().right));
        const bottom = Math.max(...children.map((child) => child.getBoundingClientRect().bottom));
        return { x, y, width: right - x, height: bottom - y };
    };
    const substantial = (el) => {
        if (!el || ignored.has(el.tagName)) return false;
        const box = rectFor(el);
        return box.width > 20 && box.height > 16 &&
            ((el.innerText || el.textContent || '').trim().length >= 12 ||
             !!el.querySelector('img,picture,video,canvas'));
    };
    const contentRoot = document.querySelector('main') || document.querySelector('[role="main"]') || document.body;
    if (!contentRoot) return [];
    // Prefer semantic sections independent of how many custom/display:contents
    // wrappers lie between <body>, <main>, and the content.
    const explicit = [...document.querySelectorAll('section,article,header,footer,[role="region"]')]
        .filter((el) => substantial(el) && el.closest('body') && el !== contentRoot);
    const noOverlap = (nodes) => nodes.filter((el) => !nodes.some((other) => other !== el && other.contains(el)));
    let roots = noOverlap(explicit);
    // Ignore whole-page header/footer wrappers only when they swallow all content.
    roots = roots.filter((el) => el.tagName !== 'HEADER' && el.tagName !== 'FOOTER' ||
        el.closest('main') || rectFor(el).height < (document.documentElement.scrollHeight || Infinity) * 0.8);
    if (roots.length < 2) {
        // Descend through single-child and zero-sized wrappers. Stop once a
        // container has multiple meaningful children that form visual units.
        let holder = contentRoot;
        for (let depth = 0; depth < 12; depth++) {
            const children = [...holder.children].filter((child) => substantial(child));
            if (children.length > 1) {
                roots = children;
                break;
            }
            if (children.length !== 1) break;
            holder = children[0];
        }
    }
    // If only one coarse section remains, split on top-level headings or
    // their nearest substantial visual containers, avoiding nested duplication.
    if (roots.length < 2) {
        const headings = [...contentRoot.querySelectorAll('h1,h2')].filter(visible);
        const entries = [];
        for (const heading of headings) {
            let node = heading;
            while (node.parentElement && node.parentElement !== contentRoot &&
                node.parentElement !== document.body) {
                const parent = node.parentElement;
                const count = [...parent.children].filter(substantial).length;
                if (count > 1 && structural.has(parent.tagName)) break;
                if (rectFor(parent).height > 1000 && entries.length) break;
                node = parent;
                if (structural.has(node.tagName)) break;
            }
            if (substantial(node) && !entries.includes(node)) entries.push(node);
        }
        const distinct = noOverlap(entries);
        if (distinct.length >= 2) roots = distinct;
    }
    if (!roots.length && substantial(contentRoot)) roots = [contentRoot];
    const required = 'nav,header,footer,form,dialog,[role="navigation"],[role="dialog"],[role="alertdialog"]';
    if (includeRequiredRoots) {
        const landmarks = [...document.body.querySelectorAll(required)]
            .filter(element => visible(element) && !roots.some(root => root.contains(element) || element.contains(root)));
        roots.push(...noOverlap(landmarks));
    }
    // Separate compact templates often use non-semantic wrappers. Only recover
    // a visible, independently owned root with an unambiguous measured desktop title.
    if (Array.isArray(compactLabels) && compactLabels.length) {
        const key = (value) => (value || '').normalize('NFKC').trim().replace(/\s+/g, ' ').toLowerCase();
        const requested = new Set(compactLabels.slice(0, 60).map(key).filter(Boolean));
        const candidates = new Map();
        const heading = 'h1,h2,h3,h4,[role="heading"]';
        for (const node of contentRoot.querySelectorAll(heading + ',p,div,span,strong')) {
            if (!visible(node) || node.closest('nav,header,footer,aside,a,button,[role="dialog"],[role="tab"],[role="tablist"],[role="button"]')) continue;
            const label = key(node.innerText);
            if (!requested.has(label) || (node.children.length && [...node.children].some(child => key(child.innerText) === label))) continue;
            let candidate = node.parentElement;
            // A wrapped title is possible; never ascend beyond the first visually
            // substantial root that owns more than the title itself.
            for (let depth=0; candidate && candidate!==contentRoot && depth<3; depth++, candidate=candidate.parentElement) {
                const content = key(candidate.innerText);
                if (!substantial(candidate) || content.length < label.length + 16) continue;
                const firstHeading = [...candidate.querySelectorAll(heading)].find(visible);
                if (firstHeading && firstHeading!==node && !firstHeading.contains(node) &&
                    !node.contains(firstHeading) && !content.startsWith(label+' ') &&
                    !firstHeading.parentElement?.parentElement?.contains(node)) break;
                if (!roots.some(root => root.contains(candidate) || candidate.contains(root))) {
                    if (!candidates.has(label)) candidates.set(label, { heading: new Set(), plain: new Set() });
                    candidates.get(label)[node.matches(heading) ? 'heading' : 'plain'].add(candidate);
                }
                break;
            }
        }
        const unique = [...candidates.values()].flatMap(({ heading, plain }) => {
            const choices = heading.size ? heading : plain;
            return choices.size===1 ? [...choices] : [];
        });
        roots.push(...unique.filter((candidate,index) => !unique.some((other,i) => i!==index &&
            (candidate.contains(other)||other.contains(candidate)))));
    }
    const ordered = [...new Set(roots)].filter(element => substantial(element) || includeRequiredRoots &&
        visible(element) && element.matches(required)).sort((a, b) => {
        const ar = rectFor(a);
        const br = rectFor(b);
        return ar.y - br.y || ar.x - br.x;
    });

    const normalize = (text) => (text || '').replace(/\s+/g, ' ').trim();
    const textOf = (el) => normalize(el.innerText || el.textContent);
    const sourceRef = (el) => {
        const parts = [];
        const literal = (value) => '"' + value.replace(/[^\w-]/gu, (char) => '\\' + char.codePointAt(0).toString(16) + ' ') + '"';
        for (let node = el; node && node !== document.documentElement; node = node.parentElement) {
            const id = node.id && '[id=' + literal(node.id) + ']';
            const key = node.getAttribute('data-dc-tpl');
            const selector = key && node.localName + '[data-dc-tpl=' + literal(key) + ']';
            const unique = [id, selector].find((value) => value && document.querySelectorAll(value).length === 1);
            if (unique) {
                parts.unshift(unique);
                break;
            }
            const siblings = [...(node.parentElement?.children || [])].filter((other) => other.localName === node.localName);
            parts.unshift(node.localName + ':nth-of-type(' + (siblings.indexOf(node) + 1) + ')');
        }
        return parts.join(' > ');
    };
    const isPositioned = (el) => ['absolute', 'fixed'].includes(getComputedStyle(el).position);
    const overlap = (a, b) => Math.max(0, Math.min(a.x + a.width, b.x + b.width) - Math.max(a.x, b.x)) *
        Math.max(0, Math.min(a.y + a.height, b.y + b.height) - Math.max(a.y, b.y));
    const rootKind = (el, index, geometry) => {
        const text = textOf(el);
        if (el.matches('dialog,[role="dialog"],[role="alertdialog"],[aria-modal="true"]')) return 'overlay';
        if (geometry && isPositioned(el) && Number(getComputedStyle(el).zIndex) > 0 &&
            /\b(?:continue to (?:the )?(?:site|website)|close (?:dialog|popup|offer)|dismiss)\b/i.test(text)) {
            const bounds = rectFor(el);
            if (ordered.some((other) => other !== el && !isPositioned(other) && overlap(bounds, rectFor(other)) >= bounds.width * bounds.height * 0.5)) {
                return 'overlay';
            }
        }
        if (el.matches('header,[role="banner"]') && !el.closest('article,section')) return 'header';
        if (includeRequiredRoots && el.matches('nav,[role="navigation"]') && rectFor(el).y < 200) return 'header';
        if (el.matches('footer,[role="contentinfo"]') && !el.closest('article,section')) return 'footer';
        if (index === ordered.length - 1 && el.querySelectorAll('a[href]').length >= 3 &&
            /\bprivacy policy\b/i.test(text) && /\b(?:all rights reserved|terms of use|cookie preferences)\b/i.test(text)) return 'footer';
        if (el.matches('form,[role="form"],[role="tablist"],[aria-roledescription="carousel"]') ||
            /\b(?:email address|e-mail address)\b/i.test(text) && /\bsubscribe\b/i.test(text) && text.length < 240) return 'interactive';
        return 'content';
    };
    const rootLabel = (el, kind, geometry = true) => {
        if (kind === 'header') return 'Site header';
        const image = el.querySelector('img[alt]');
        if (kind === 'footer') return !textOf(el) && image?.alt ? normalize(image.alt) : 'Site footer';
        if (kind === 'interactive' && /\bsubscribe\b/i.test(textOf(el))) return 'Newsletter signup';
        const labelled = normalize((el.getAttribute('aria-labelledby') || '').split(/\s+/)
            .map((id) => document.getElementById(id)?.textContent || '').join(' '));
        const heading = [...el.querySelectorAll('h1,h2,h3,h4,[role="heading"]')].find((node) => !geometry || visible(node));
        const headingLabel = heading && textOf(heading);
        const directText = [...el.querySelectorAll('div,p,span')].find((node) => {
            const ownText = normalize([...node.childNodes].filter((part) => part.nodeType === 3).map((part) => part.textContent).join(' '));
            return (!geometry || visible(node)) && ownText.length >= 3 && ownText.length <= 85 &&
                /[\p{L}]/u.test(ownText) && !node.closest('a,button,[role="button"]');
        });
        const idLabel = normalize(el.id.replace(/[-_]+/g, ' ')).replace(/^./, (char) => char.toUpperCase());
        const name = normalize(el.getAttribute('aria-label')) || labelled || headingLabel || idLabel ||
            (directText && textOf(directText)) || normalize(image?.alt) || textOf(el) || 'Untitled content';
        return (kind === 'overlay' ? 'Overlay · ' + name : name).slice(0, 100);
    };
    const overhangsFor = (el, root) => {
        const nodes = [...el.querySelectorAll('*')].filter((node) => {
            if (!visible(node) || !isPositioned(node)) return false;
            const b = node.getBoundingClientRect();
            return b.left < root.x - 2 || b.top < root.y - 2 ||
                b.right > root.x + root.width + 2 || b.bottom > root.y + root.height + 2;
        });
        return noOverlap(nodes).slice(0, 12).map((node) => {
            const b = node.getBoundingClientRect();
            return {
                sourceRef: sourceRef(node), label: textOf(node).slice(0, 100), position: getComputedStyle(node).position,
                bounds: { x: b.x, y: b.y, width: b.width, height: b.height },
                edges: {
                    top: Math.max(0, root.y - b.top), right: Math.max(0, b.right - root.x - root.width),
                    bottom: Math.max(0, b.bottom - root.y - root.height), left: Math.max(0, root.x - b.left),
                },
            };
        });
    };
    const inspectCapture = (root, kind, overhangs) => {
        const notices = [];
        const disclosures = new Map();
        const text = textOf(root);
        const controls = [...root.querySelectorAll('button,[role="button"],input,select,textarea,[role="tab"]')].filter(visible);
        const controlName = (node) => normalize(node.getAttribute('aria-label') || textOf(node));
        const booking = /\bcheck (?:availability|rates?)\b/i.test(text) &&
            controls.some((node) => /\b(?:nights?|guests?|rate preference)\b/i.test(controlName(node)));
        const slideButtons = controls.filter((node) => /^(?:previous|next|go to) (?:photo|slide)\b/i.test(controlName(node)));
        const carousel = new Map();
        const staticControls = new Set();
        for (const button of slideButtons) {
            let viewport = button.parentElement;
            while (viewport && root.contains(viewport) && !['hidden', 'clip'].includes(getComputedStyle(viewport).overflowX)) {
                viewport = viewport.parentElement;
            }
            if (!viewport || !root.contains(viewport)) continue;
            const bounds = rectFor(viewport);
            const strip = [...viewport.children].find((child) => getComputedStyle(child).display === 'flex' &&
                child.children.length >= 2 && rectFor(child).width > bounds.width * 1.5);
            if (!strip) continue;
            if (carousel.has(strip)) {
                staticControls.add(button);
                continue;
            }
            const slides = [...strip.children];
            const active = slides
                .map((slide, index) => ({ index, area: overlap(bounds, rectFor(slide)) }))
                .sort((a, b) => b.area - a.area)[0];
            if (active.area > 0 && slides.length <= 12) {
                carousel.set(strip, active.index);
                staticControls.add(button);
            }
        }
        const newsletter = kind === 'interactive' && /\bsubscribe\b/i.test(text);
        const map = /\b(?:interactive|static) map\b/i.test(text) ||
            !!root.querySelector('[role="application"][aria-label*="map" i],iframe[title*="map" i]');
        if (booking) notices.push('Booking controls become editable static content. Date, guest, rate and availability actions require a booking integration.');
        if (slideButtons.length) notices.push('The carousel and room selector become static content. Slide navigation and room switching require a separate implementation.');
        if (carousel.size) notices.push('The visible slide stays in the layout. Other captured slides are editable under Additional captured slides.');
        if (newsletter) notices.push('Newsletter fields and subscribe actions are a static mock-up. Connect a form and subscription service separately.');
        if (map) notices.push('Map content is a static snapshot. Interactive maps require a separate embed or integration.');

        const nativeDetails = root.querySelectorAll('details > summary').length;
        if (nativeDetails) notices.push('Source Details controls use native editable Gutenberg Details blocks.');
        const faqLabel = /\b(?:frequently asked questions|faqs?)\b/i;
        const faq = faqLabel.test(text) || [...root.querySelectorAll('h1,h2,h3,[role="heading"]')].some((heading) => faqLabel.test(textOf(heading)));
        const questions = controls.filter((node) => /\?$/.test(controlName(node)));
        if (faq && questions.length) {
            for (const trigger of questions) {
                const row = trigger.parentElement;
                const answer = trigger.nextElementSibling;
                if (row && row !== root && row.firstElementChild === trigger && answer &&
                    !answer.nextElementSibling && visible(answer) && textOf(answer)) {
                    disclosures.set(row, trigger);
                }
            }
            if (disclosures.size) {
                notices.push(disclosures.size + ' FAQ answer(s) present in the captured DOM use native Gutenberg Details blocks.');
            }
            if (questions.length > disclosures.size) {
                notices.push((questions.length - disclosures.size) + ' additional FAQ question(s) are editable text. Their answers were unavailable in the captured state.');
            }
        }
        const covered = booking || slideButtons.length || newsletter || map || (faq && questions.length);
        if (!covered && (controls.length || root.matches('form,[role="form"]') || root.querySelector('form'))) {
            notices.push('Source form, tab and button actions require review. The Pattern preserves static content and ordinary links.');
        }
        if (overhangs.length) notices.push('Elements that extend past the source boundary are placed in the native layout flow.');

        const fontFaces = new Set([...(document.fonts || [])].map((font) => font.family.replace(/^["']|["']$/g, '')));
        const sourceFonts = new Set();
        const unsupported = new Set();
        for (const node of [root, ...root.querySelectorAll('*')]) {
            if (!visible(node)) continue;
            const style = getComputedStyle(node);
            const font = style.fontFamily.split(',')[0].trim().replace(/^["']|["']$/g, '');
            if (fontFaces.has(font)) sourceFonts.add(font);
            if (style.fontFeatureSettings && style.fontFeatureSettings !== 'normal') unsupported.add('OpenType feature settings');
            if (style.fontVariationSettings && style.fontVariationSettings !== 'normal') unsupported.add('font variation axes');
            if (style.fontVariantCaps && style.fontVariantCaps !== 'normal') unsupported.add('font-variant capitalization');
            if (node.tagName === 'IMG' && (style.filter !== 'none' || style.mixBlendMode !== 'normal')) unsupported.add('image filters or blending');
        }
        if (sourceFonts.size) notices.push('Source font dependencies: ' + [...sourceFonts].sort().join(', ') +
            '. Family names stay in the Pattern. The preview and WordPress use fallbacks where those fonts are unavailable.');
        if (unsupported.size) notices.push('Visual differences can include ' + [...unsupported].join(', ') + '.');
        return { notices, disclosures, carousel, staticControls };
    };

    const properties = [
        'display', 'color', 'background-color', 'background-image', 'background-size',
        'background-position', 'font-family', 'font-size', 'font-weight', 'line-height',
        'letter-spacing', 'text-align', 'text-transform', 'padding', 'margin', 'gap',
        'column-gap', 'row-gap', 'grid-template-columns', 'grid-column-start',
        'grid-column-end', 'flex-direction', 'flex-grow', 'flex-shrink', 'flex-basis',
        'flex-wrap', 'align-items', 'justify-content', 'width', 'max-width',
        'min-height', 'aspect-ratio', 'box-sizing', 'position', 'opacity',
        'border-bottom-color', 'border-bottom-style', 'border-bottom-width',
        'transform', 'visibility', 'overflow',
    ];
    const typography = new Set(['color', 'font-family', 'font-size', 'font-weight', 'line-height',
        'letter-spacing', 'text-align', 'text-transform']);
    const computedStyles = (original, copy) => {
        const style = getComputedStyle(original);
        const hasText = /^(?:H[1-6]|P|A|BUTTON|SPAN)$/.test(original.tagName) ||
            [...original.childNodes].some((node) => node.nodeType === 3 && node.textContent.trim());
        const authoredTracks = original.computedStyleMap?.().get('grid-template-columns')?.toString() ||
            original.style?.gridTemplateColumns;
        if (style.display === 'grid' && authoredTracks && authoredTracks !== 'none') {
            copy.dataset.syndamorphTracks = authoredTracks;
        }
        if (original.tagName === 'IMG' && /^\d+(?:\.\d+)?px$/.test(style.maxWidth)) {
            copy.dataset.syndamorphImageWidth = style.maxWidth;
        }
        if (/^\d+(?:\.\d+)?px$/.test(original.style?.width) && !isPositioned(original)) {
            copy.dataset.syndamorphContentWidth = original.style.width;
        }
        if (style.display === 'none' || ['hidden', 'collapse'].includes(style.visibility)) {
            copy.dataset.syndamorphHidden = '';
        }
        // Freeze a visible snapshot as it appeared in the capture. Animation
        // start values on the original inline styles may hide the current DOM.
        copy.style.removeProperty('animation');
        copy.style.removeProperty('transition');
        for (const prop of properties) {
            if (typography.has(prop) && !hasText && prop !== 'text-align') continue;
            const value = style.getPropertyValue(prop);
            if (!value) continue;
            if (['none', 'normal', 'auto', 'initial', '0px', 'rgba(0, 0, 0, 0)'].includes(value) &&
                !['display', 'transform', 'margin', 'gap', 'column-gap', 'row-gap', 'overflow'].includes(prop)) continue;
            if (prop === 'width' && (original.tagName === 'BODY' || original.tagName === 'MAIN')) continue;
            copy.style.setProperty(prop, value);
        }
    };
    const copyContent = (root, coverage) => {
        // Walk original and clone in parallel; removing nodes during the walk
        // must not misalign style mapping.
        const clone = root.cloneNode(true);
        const walk = (original, copied) => {
            if (ignored.has(original.tagName)) { copied.remove(); return; }
            for (const attr of [...copied.attributes]) {
                if (/^on/i.test(attr.name) || ['srcdoc', 'integrity', 'nonce'].includes(attr.name)) copied.removeAttribute(attr.name);
            }
            if (original.tagName === 'FORM') copied.removeAttribute('action');
            computedStyles(original, copied);
            const trigger = coverage.disclosures.get(original);
            if (trigger) {
                copied.dataset.syndamorphDisclosure = 'open';
                copied.children[[...original.children].indexOf(trigger)].dataset.syndamorphSummary = '';
            }
            if (coverage.carousel.has(original)) copied.dataset.syndamorphSlide = coverage.carousel.get(original);
            if (coverage.staticControls.has(original)) copied.dataset.syndamorphStaticControl = '';
            if (original.tagName === 'IMG' && original.currentSrc) copied.setAttribute('src', original.currentSrc);
            for (const name of ['src', 'href']) {
                const value = copied.getAttribute(name);
                if (!value) continue;
                try {
                    const resolved = new URL(value, document.baseURI);
                    if (!['http:', 'https:'].includes(resolved.protocol)) copied.removeAttribute(name);
                    else copied.setAttribute(name, resolved.href);
                } catch (_) { copied.removeAttribute(name); }
            }
            const sourceElements = [...original.children];
            const copiedElements = [...copied.children];
            sourceElements.forEach((child, i) => walk(child, copiedElements[i]));
        };
        walk(root, clone);
        clone.dataset.syndamorphCapture = 'browser';
        clone.dataset.syndamorphViewport = document.defaultView.innerWidth;
        if (coverage.notices.length) clone.dataset.syndamorphNotices = JSON.stringify(coverage.notices);
        const bounds = root.getBoundingClientRect();
        // Preserve a positioned banner's vertical whitespace without carrying
        // absolute coordinates into the editable block tree.
        if (/^\d+(?:\.\d+)?px$/.test(root.style.height)) {
            const lead = [...root.children].find((child) => visible(child) && isPositioned(child));
            if (lead) {
                clone.dataset.syndamorphLeadTop = Math.max(0, Math.round(lead.getBoundingClientRect().top - bounds.top));
                clone.dataset.syndamorphLeadInset = Math.max(0, Math.round(lead.getBoundingClientRect().left - bounds.left));
            }
        }
        const html = clone.outerHTML;
        if (new TextEncoder().encode(html).length > maxHtml) return null;
        return html;
    };
    // Some prototypes use layoutless custom elements or reveal content only
    // after browser effects. DOM content may exist even when no node has a
    // measurable box. In that case avoid claiming visual geometry: partition
    // the document by its headings and preserve the relevant HTML fragments.
    if (!ordered.length) {
        const headings = [...contentRoot.querySelectorAll('h1,h2')]
            .filter((heading) => !heading.closest('script,style,template,head,helmet'));
        const cleanFragment = (fragment) => {
            for (const node of [...fragment.querySelectorAll('*')]) {
                if (ignored.has(node.tagName)) {
                    node.remove();
                    continue;
                }
                for (const attr of [...node.attributes]) {
                    if (/^on/i.test(attr.name) || ['srcdoc','integrity','nonce'].includes(attr.name)) node.removeAttribute(attr.name);
                }
                if (node.tagName === 'FORM') node.removeAttribute('action');
                for (const name of ['src','href']) {
                    const value = node.getAttribute(name);
                    if (!value) continue;
                    try {
                        const resolved = new URL(value, document.baseURI);
                        if (!['http:','https:'].includes(resolved.protocol)) node.removeAttribute(name);
                        else node.setAttribute(name, resolved.href);
                    } catch (_) { node.removeAttribute(name); }
                }
            }
        };
        const makeSection = (start, end, index, label) => {
            const range = document.createRange();
            range.setStartBefore(start);
            if (end) range.setEndBefore(end);
            else range.setEnd(contentRoot, contentRoot.childNodes.length);
            const fragment = range.cloneContents();
            cleanFragment(fragment);
            const wrapper = document.createElement('section');
            wrapper.appendChild(fragment);
            const html = wrapper.outerHTML;
            const withinLimit = new TextEncoder().encode(html).length <= maxHtml;
            return {
                id: 'section-' + (index + 1),
                label: label.slice(0, 100),
                sourceRef: sourceRef(start),
                kind: 'content', overhangs: [],
                tag: 'section',
                geometryAvailable: false,
                bounds: { x: null, y: null, width: null, height: null },
                html: withinLimit ? html : null,
                error: withinLimit ? null : 'Section HTML exceeds capture limit; select a smaller section.',
            };
        };
        if (headings.length >= 2) {
            return headings.slice(0, maxSections).map((heading, index) =>
                makeSection(heading, headings[index + 1] || null, index,
                    (heading.innerText || heading.textContent || 'Untitled section').trim()));
        }
        // No headings: retain bounded, meaningful child groups under the
        // single layoutless document wrapper. Never return entire <body>.
        let holder = contentRoot;
        for (let depth = 0; depth < 12; depth++) {
            const children = [...holder.children].filter((child) =>
                !ignored.has(child.tagName) && (child.textContent || '').trim().length > 10);
            if (children.length > 1) {
                return children.slice(0, maxSections).map((node, index) => {
                    const clone = node.cloneNode(true);
                    cleanFragment(clone);
                    const html = clone.outerHTML;
                    const withinLimit = new TextEncoder().encode(html).length <= maxHtml;
                    const kind = rootKind(node, index, false);
                    return {
                        id: 'section-' + (index + 1), label: rootLabel(node, kind, false),
                        sourceRef: sourceRef(node), kind, overhangs: [],
                        tag: node.tagName.toLowerCase(), geometryAvailable: false,
                        bounds: { x: null, y: null, width: null, height: null },
                        html: withinLimit ? html : null,
                        error: withinLimit ? null : 'Section HTML exceeds capture limit; select a smaller section.',
                    };
                });
            }
            if (children.length !== 1) break;
            holder = children[0];
        }
    }

    const sections = [];
    const kinds = ordered.map((el, index) => rootKind(el, index, true));
    // Some sites render a standalone brand strip immediately above the footer.
    const last = ordered.length - 1;
    const brands = ordered[last - 1];
    if (kinds[last] === 'footer' && kinds[last - 1] === 'content' && !textOf(brands) &&
        /\bbrands\b/i.test(brands.querySelector('img[alt]')?.alt || '')) kinds[last - 1] = 'footer';
    for (const [index, el] of ordered.slice(0, maxSections).entries()) {
        const rect = rectFor(el);
        const kind = kinds[index];
        const overhangs = overhangsFor(el, rect);
        const coverage = inspectCapture(el, kind, overhangs);
        const html = inventoryOnly ? null : copyContent(el, coverage);
        sections.push({
            id: 'section-' + (sections.length + 1), label: rootLabel(el, kind),
            sourceRef: sourceRef(el), kind, overhangs, notices: coverage.notices,
            tag: el.tagName.toLowerCase(), geometryAvailable: true,
            bounds: { x: rect.x, y: rect.y, width: rect.width, height: rect.height },
            html,
            error: !inventoryOnly && html === null ? 'Section HTML exceeds capture limit; select a smaller section.' : null,
        });
    }
    if (inventoryOnly) {
        // A text introduction can proceed independently when the rest of its
        // containing region needs interactions or source asset support.
        const seen = new Set(sections.map(region => region.sourceRef));
        const leadSelectors = 'h1,h2,h3,h4,[role="heading"]';
        const interaction = 'button,input,select,textarea,a[href],img,picture,video,canvas,iframe,[role="button"],[role="tab"]';
        for (const heading of [...document.querySelectorAll(leadSelectors)].filter(visible).slice(0, 40)) {
            const region = ordered.find(root => root.contains(heading));
            if (!region) continue;
            let lead = heading;
            for (let parent = heading.parentElement; parent && parent !== region; parent = parent.parentElement) {
                if (parent.querySelector(interaction) || parent.querySelectorAll(leadSelectors).length !== 1 ||
                    textOf(parent).length > 700 || rectFor(parent).height > 430) break;
                if (substantial(parent)) lead = parent;
            }
            const following = heading.nextElementSibling;
            const siblingLead = lead === heading && following?.matches('p') && visible(following) &&
                !following.querySelector(interaction) && textOf(following).length <= 700;
            if (!siblingLead && (lead === heading || textOf(lead) === textOf(heading))) continue;
            const ref = siblingLead ? [heading, following].map(sourceRef).join('\n') : sourceRef(lead);
            if (seen.has(ref) || sections.length >= maxSections) continue;
            const parent = sourceRef(region);
            sections.push({ sourceRef: ref, label: textOf(heading).slice(0, 90) + ' introduction',
                kind: 'content', parentRef: parent, overhangs: [], geometryAvailable: true });
            seen.add(ref);
        }
    }
    return sections;
}

module.exports = { extractSections };
