<?php
declare(strict_types=1);
require_once __DIR__.'/postcodes.php';

/** Birth dates must be real calendar dates, no later than today in the UK. */
function birth_date_is_valid(string $value): bool
{
    $zone = new DateTimeZone('Europe/London');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
    return $date !== false && $date->format('Y-m-d') === $value
        && $date <= new DateTimeImmutable('today', $zone);
}

/** Optional rider DOB: age is measured today in the UK, not at the season cutoff. */
function rider_birth_date_error(string $value, ?DateTimeImmutable $today = null): ?string
{
    if ($value === '') return null;
    $zone = new DateTimeZone('Europe/London');
    $today = ($today ?? new DateTimeImmutable('today', $zone))->setTimezone($zone)->setTime(0, 0);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
    if (!$date || $date->format('Y-m-d') !== $value || $date > $today) {
        return 'Date of birth must be a valid date and cannot be in the future.';
    }
    if ($date->diff($today)->y < 5) return 'All riders must be at least 5 years old.';
    return null;
}

function birth_year_is_valid(string $value): bool
{
    return preg_match('/^[1-9][0-9]{3}$/', $value) === 1
        && (int)$value <= (int)(new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->format('Y');
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Shared navigation above a content panel. Load views/header_styles.php.
 */
/** Reusable notice for sensitive Admin settings; place inside the relevant form. */
function render_admin_settings_warning(): string
{
    return '<div class="alert alert-danger py-2 mb-3" role="note"><strong>Warning:</strong> Do not change anything on this page unless you are sure of what you are doing. Contact admin for more information.</div>';
}

function render_back_navigation(string $url, string $label, string $ariaLabel = 'Page navigation'): string
{
    return '<nav class="page-back-navigation" aria-label="' . h($ariaLabel) . '">'
        . '<a class="btn page-back-link" href="' . h($url) . '">'
        . '<span aria-hidden="true">&laquo;</span> ' . h($label) . '</a></nav>';
}

/**
 * Return the per-session token used to protect browser form submissions.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_is_valid(?string $provided): bool
{
    if (!is_string($provided) || $provided === '') {
        return false;
    }

    if (hash_equals(csrf_token(), $provided)) {
        return true;
    }

    // Compatibility for forms which were issued before the shared token was
    // introduced. These values are session-bound and will disappear naturally.
    foreach ($_SESSION as $key => $value) {
        if (is_string($key) && str_ends_with($key, '_csrf') && is_string($value) && hash_equals($value, $provided)) {
            return true;
        }
    }

    return false;
}

function csrf_input(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/**
 * Add the shared token to every browser POST form. Existing page-specific
 * tokens are retained for backwards compatibility during rollout.
 */
function csrf_protect_forms(string $html): string
{
    return preg_replace_callback('~(<form\\b[^>]*>)(.*?</form\\s*>)~is', static function (array $match): string {
        $form = $match[0];
        $isPost = preg_match('~\\bmethod\\s*=\\s*(["\\\'])post\\1~i', $match[1]) === 1
            || preg_match('~\\bformmethod\\s*=\\s*(["\\\'])post\\1~i', $form) === 1;
        $hasToken = preg_match('~\\bname\\s*=\\s*(["\\\'])csrf\\1~i', $form) === 1;

        return $isPost && !$hasToken ? $match[1] . csrf_input() . $match[2] : $form;
    }, $html) ?? $html;
}

function csrf_protect_admin_forms(string $html): string
{
    return csrf_protect_forms($html);
}

function rich_html_url_is_allowed(string $url): bool
{
    $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $normalised = preg_replace('/[\x00-\x20]+/', '', $url) ?? '';
    if ($normalised === '' || str_starts_with($normalised, '#') || str_starts_with($normalised, '/')) return true;
    return in_array(strtolower((string)parse_url($normalised, PHP_URL_SCHEME)), ['http', 'https', 'mailto', 'tel'], true);
}

/** Server-side allowlist for tags, attributes and URL schemes in rich text. */
function sanitize_rich_html(string $value): string
{
    if (trim($value) === '') return '';
    if (!class_exists(DOMDocument::class)) return h($value);
    $allowedTags = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'a', 'span', 'div', 'img', 'h2', 'h3', 'h4', 'blockquote'];
    $removeWithContents = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'base', 'meta', 'link', 'form', 'input', 'button'];
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument('1.0', 'UTF-8');
    // loadHTML otherwise assumes a legacy encoding, even with a UTF-8 DOMDocument.
    $document->loadHTML('<?xml encoding="UTF-8"><div id="rich-html-root">' . $value . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($previous);
    $root = $document->getElementById('rich-html-root');
    if (!$root) return h($value);
    $nodes = iterator_to_array((new DOMXPath($document))->query('.//*', $root) ?: []);
    foreach (array_reverse($nodes) as $node) {
        if (!$node instanceof DOMElement || $node === $root) continue;
        $tag = strtolower($node->tagName);
        if (in_array($tag, $removeWithContents, true)) { $node->parentNode?->removeChild($node); continue; }
        if (!in_array($tag, $allowedTags, true)) {
            while ($node->firstChild) $node->parentNode?->insertBefore($node->firstChild, $node);
            $node->parentNode?->removeChild($node); continue;
        }
        $saved = [];
        foreach ($node->attributes ?? [] as $attribute) $saved[strtolower($attribute->name)] = $attribute->value;
        foreach (array_keys($saved) as $attribute) $node->removeAttribute($attribute);
        // Preserve editor text formatting using a strict CSS value allowlist.
        $safeStyles = [];
        foreach (explode(';', $saved['style'] ?? '') as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) continue;
            [$property, $cssValue] = array_map('trim', $parts);
            $property = strtolower($property);
            $valid = match ($property) {
                'color', 'background-color' => preg_match('/^(#[a-f0-9]{3,8}|[a-z]+|rgba?\([\d.,%\s]+\))$/i', $cssValue),
                'font-weight' => preg_match('/^(normal|bold|[1-9]00)$/i', $cssValue),
                'font-style' => preg_match('/^(normal|italic|oblique)$/i', $cssValue),
                'text-decoration' => preg_match('/^(none|underline|line-through|underline line-through)$/i', $cssValue),
                'text-align' => preg_match('/^(left|right|center|justify)$/i', $cssValue),
                'font-size' => preg_match('/^\d+(\.\d+)?(px|pt|em|rem|%)$/i', $cssValue),
                default => false,
            };
            if ($valid) $safeStyles[] = $property . ': ' . $cssValue;
        }
        if ($safeStyles) $node->setAttribute('style', implode('; ', $safeStyles));
        if ($tag === 'a' && isset($saved['href']) && rich_html_url_is_allowed($saved['href'])) {
            $node->setAttribute('href', trim(html_entity_decode($saved['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (($saved['target'] ?? '') === '_blank') $node->setAttribute('target', '_blank');
            if (($saved['target'] ?? '') === '_blank') $node->setAttribute('rel', 'noopener noreferrer');
            if (isset($saved['title'])) $node->setAttribute('title', $saved['title']);
        }
        if ($tag === 'img' && isset($saved['src']) && rich_html_url_is_allowed($saved['src'])) {
            $node->setAttribute('src', trim(html_entity_decode($saved['src'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            foreach (['alt', 'title'] as $attribute) if (isset($saved[$attribute])) $node->setAttribute($attribute, $saved[$attribute]);
            foreach (['width', 'height'] as $attribute) if (isset($saved[$attribute]) && ctype_digit($saved[$attribute])) $node->setAttribute($attribute, $saved[$attribute]);
        }
    }
    $html = '';
    foreach ($root->childNodes as $child) $html .= $document->saveHTML($child);
    return $html;
}

/** Plain-text summaries for rich content inside linked calendar cards. */
function rich_html_plain_text(string $value): string
{
    $html = sanitize_rich_html($value);
    $html = preg_replace('/<br\b[^>]*>|<\/(?:p|div|li|h[2-4]|blockquote)>/i', ' ', $html) ?? $html;
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** Ignore empty editor paragraphs while retaining image-only content. */
function rich_html_has_content(string $value): bool
{
    $html = sanitize_rich_html($value);
    $text = preg_replace('/[\s\x{00a0}\x{200b}\x{feff}]+/u', '', rich_html_plain_text($html)) ?? '';
    return $text !== '' || preg_match('/<img\b[^>]*\bsrc="[^"]+"/i', $html) === 1;
}

/** Identify purchased entries and logbooks using their saved names. */
function booking_entry_description(array $item, string $title): string
{
    $type = strtolower((string)($item['booking_type'] ?? 'ride'));
    $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
    if ($type === 'membership') return $title;
    if ($type === 'horse_logbook') {
        $horseName = trim((string)($meta['horse_name'] ?? $item['horse_name'] ?? ''));
        return 'Logbook' . ($horseName !== '' ? ': ' . $horseName : '');
    }
    $parts = [$title];
    foreach (['rider_name', 'horse_name'] as $field) {
        $name = trim((string)($meta[$field] ?? $item[$field] ?? ''));
        if ($name !== '') $parts[] = $name;
    }
    return implode(' | ', $parts);
}

/** Preserve sanitised markup while limiting decoded text and closing every tag. */
function rich_html_excerpt(string $value, int $limit = 1000): string
{
    if ($limit <= 0) return '';
    $html = sanitize_rich_html($value);
    if (!class_exists(DOMDocument::class)) {
        $text = rich_html_plain_text($value);
        return h(mb_substr($text, 0, $limit, 'UTF-8'))
            . (mb_strlen($text, 'UTF-8') > $limit ? '…' : '');
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div id="excerpt-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $document->getElementById('excerpt-root');
    if (!$root) return '';
    // Formatting whitespace counts as one visible space; entities count as their decoded character.
    $normalise = static fn(string $text): string => preg_replace('/[\s\x{00a0}]+/u', ' ', $text) ?? '';
    $nodes = iterator_to_array((new DOMXPath($document))->query('.//text()', $root));
    $total = 0;
    foreach ($nodes as $node) $total += mb_strlen($normalise($node->nodeValue), 'UTF-8');
    if ($total > $limit) {
        $count = 0;
        $paragraphEnd = null;
        $findParagraphEnd = static function (DOMNode $parent) use (&$findParagraphEnd, &$count, &$paragraphEnd, $limit, $normalise): void {
            foreach ($parent->childNodes as $node) {
                if ($node instanceof DOMText) {
                    $count += mb_strlen($normalise($node->nodeValue), 'UTF-8');
                } else {
                    $findParagraphEnd($node);
                    if ($node instanceof DOMElement && $node->tagName === 'p'
                        && $count <= $limit && trim($normalise($node->textContent)) !== '') {
                        $paragraphEnd = $node;
                    }
                }
                if ($count > $limit) return;
            }
        };
        $findParagraphEnd($root);
        if ($paragraphEnd) {
            // Remove following content at every nesting level, preserving enclosing tags.
            for ($node = $paragraphEnd; $node !== $root; $node = $node->parentNode) {
                while ($node->nextSibling) $node->parentNode->removeChild($node->nextSibling);
            }
            $paragraphEnd->appendChild($document->createTextNode('…'));
            $total = 0;
        }
        // With no complete paragraph available, retain the word-boundary fallback below.
    }
    if ($total > $limit) {
        $remaining = $limit;
        $finished = false;
        $truncate = static function (DOMNode $parent) use (&$truncate, &$remaining, &$finished, $normalise): void {
            foreach (iterator_to_array($parent->childNodes) as $node) {
                if ($finished) {
                    $parent->removeChild($node);
                    continue;
                }
                if ($node instanceof DOMText) {
                    $text = $normalise($node->nodeValue);
                    $length = mb_strlen($text, 'UTF-8');
                    if ($length > $remaining) {
                        $cut = mb_substr($text, 0, $remaining, 'UTF-8');
                        if (mb_substr($text, $remaining, 1, 'UTF-8') !== ' ') {
                            $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
                            if ($space !== false) $cut = mb_substr($cut, 0, $space, 'UTF-8');
                        }
                        $node->nodeValue = rtrim($cut) . '…';
                        $finished = true;
                    } else {
                        $node->nodeValue = $text;
                        $remaining -= $length;
                        if ($remaining === 0) {
                            $node->nodeValue = rtrim($text) . '…';
                            $finished = true;
                        }
                    }
                } elseif ($node->hasChildNodes()) {
                    $truncate($node);
                }
            }
        };
        $truncate($root);
    }
    $result = '';
    foreach ($root->childNodes as $node) $result .= $document->saveHTML($node);
    return $result;
}

/** First non-empty paragraph, measured as visible UTF-8 text including spaces. */
function rich_html_first_paragraph_excerpt(string $value, int $limit = 400): string
{
    $html = sanitize_rich_html($value);
    $paragraphs = [];
    preg_match_all('/<p\b[^>]*>(.*?)<\/p>/is', $html, $matches);
    $paragraphs = $matches[1];
    if (!$paragraphs) {
        // Legacy text may use divs, line breaks or plain newlines instead of p tags.
        $paragraphs = preg_split('/<br\b[^>]*>|<\/(?:div|li|h[1-6]|blockquote)>|\R\s*\R/i', $html) ?: [];
    }
    $text = '';
    foreach ($paragraphs as $paragraph) {
        $text = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', rich_html_plain_text($paragraph)) ?? '');
        if ($text !== '') break;
    }
    if ($limit <= 0) return '';
    if (mb_strlen($text, 'UTF-8') <= $limit) return $text;
    $cut = mb_substr($text, 0, $limit - 1, 'UTF-8');
    if (mb_substr($text, $limit - 1, 1, 'UTF-8') !== ' ') {
        $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($lastSpace !== false) $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
    }
    return rtrim($cut) . '…';
}

function render_wysiwyg(string $value): string
{
    $html = sanitize_rich_html($value);
    if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'ride_notes.php') {
        $html = '<style>.main-img,.thumb{border-radius:8px}@media (min-width:768px){main .card .row.g-4 > .col-md-5{order:2}}</style>' . $html;
    }
    return $html;
}

function tinymce_base_config(): array
{
    return [
        'base_url' => '/assets/tinymce/6.8.6',
        'suffix' => '.min',
        'menubar' => 'file edit view format',
        'branding' => false,
        'plugins' => 'advlist autolink lists link image charmap anchor searchreplace visualblocks code fullscreen insertdatetime media table preview help wordcount',
        'toolbar' => 'undo redo | link | bold italic underline strikethrough | fontfamily fontsize blocks | alignleft aligncenter alignright alignjustify | outdent indent | numlist bullist | forecolor backcolor | pagebreak | charmap | fullscreen preview code | insertfile image media link anchor',
        'height' => 300,
        'default_link_target' => '_blank',
        'convert_urls' => false,
        'statusbar' => false,
        'toolbar_mode' => 'sliding',
    ];
}

function render_tinymce_bootstrap(): void
{
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    $baseConfigJson = json_encode(tinymce_base_config(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    ?>
    <script src="/assets/tinymce/6.8.6/tinymce.min.js" referrerpolicy="origin"></script>
    <script>
        window.ildraTinyMceBaseConfig = <?php echo $baseConfigJson ?: '{}'; ?>;
        window.ildraTinyMceConfig = function(overrides) {
            const base = Object.assign({}, window.ildraTinyMceBaseConfig || {});
            return Object.assign(base, overrides || {});
        };
        window.ildraNewsTinyMceConfig = function(selector) {
            const allowedTags = new Set(['P','BR','H2','H3','H4','BLOCKQUOTE','STRONG','B','EM','I','U','UL','OL','LI','A']);
            const removeTags = new Set(['SCRIPT','STYLE','META','LINK','TITLE','IMG','OBJECT','EMBED','IFRAME']);
            return window.ildraTinyMceConfig({
                selector: selector,
                paste_data_images: false,
                paste_webkit_styles: 'none',
                paste_remove_styles_if_webkit: true,
                valid_elements: 'p,br,h2,h3,h4,blockquote,strong,b,em,i,u,ul,ol,li,a[href|target|rel]',
                invalid_elements: 'script,style,meta,link,title,img,object,embed,iframe',
                paste_preprocess: function (plugin, args) {
                    const template = document.createElement('template');
                    template.innerHTML = args.content || '';
                    const comments = document.createTreeWalker(template.content, NodeFilter.SHOW_COMMENT);
                    const commentsToRemove = [];
                    while (comments.nextNode()) commentsToRemove.push(comments.currentNode);
                    commentsToRemove.forEach(function (comment) { comment.remove(); });
                    Array.from(template.content.querySelectorAll('*')).reverse().forEach(function (element) {
                        if (removeTags.has(element.tagName)) {
                            element.remove();
                            return;
                        }
                        if (!allowedTags.has(element.tagName)) {
                            element.replaceWith(...Array.from(element.childNodes));
                            return;
                        }
                        Array.from(element.attributes).forEach(function (attribute) {
                            if (element.tagName !== 'A' || !['href','target'].includes(attribute.name.toLowerCase())) {
                                element.removeAttribute(attribute.name);
                            }
                        });
                        if (element.tagName === 'A') {
                            const href = (element.getAttribute('href') || '').trim();
                            if (/^(?:javascript|data):/i.test(href)) element.removeAttribute('href');
                            if (element.getAttribute('target') === '_blank') element.setAttribute('rel', 'noopener');
                        }
                    });
                    const textNodes = document.createTreeWalker(template.content, NodeFilter.SHOW_TEXT);
                    while (textNodes.nextNode()) textNodes.currentNode.nodeValue = textNodes.currentNode.nodeValue.replace(/\u00a0/g, ' ');
                    args.content = template.innerHTML;
                }
            });
        };
    </script>
    <?php
}


function render_password_reveal_assets(): void
{
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;
    ?>
    <style>
        .password-reveal-wrap {
            position: relative;
        }
        .password-reveal-wrap > input[type="password"],
        .password-reveal-wrap > input[data-password-reveal="1"] {
            padding-right: 3rem;
        }
        .password-reveal-btn {
            position: absolute;
            top: 50%;
            right: 0.55rem;
            width: 2rem;
            height: 2rem;
            transform: translateY(-50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 0;
            border-radius: 999px;
            background: transparent;
            color: #476146;
            line-height: 1;
            cursor: pointer;
            z-index: 2;
        }
        .password-reveal-btn:hover,
        .password-reveal-btn:focus-visible,
        .password-reveal-btn.is-revealing {
            background: rgba(20, 97, 24, 0.1);
            color: #146118;
            outline: none;
        }
        .password-reveal-btn svg {
            width: 1.1rem;
            height: 1.1rem;
            display: block;
        }
        .password-reveal-wrap > input.form-control-sm + .password-reveal-btn {
            width: 1.75rem;
            height: 1.75rem;
            right: 0.45rem;
        }
    </style>
    <script>
        (function() {
            const icon = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            const enhance = (input) => {
                if (!input || input.dataset.passwordReveal === '1' || input.disabled || input.readOnly) return;
                input.dataset.passwordReveal = '1';
                const wrap = document.createElement('span');
                wrap.className = 'password-reveal-wrap d-block';
                input.parentNode.insertBefore(wrap, input);
                wrap.appendChild(input);
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'password-reveal-btn';
                btn.innerHTML = icon;
                btn.setAttribute('aria-label', 'Show password');
                btn.setAttribute('title', 'Show password');
                wrap.appendChild(btn);

                const show = () => {
                    input.type = 'text';
                    btn.classList.add('is-revealing');
                    btn.setAttribute('aria-label', 'Hide password');
                    btn.setAttribute('title', 'Hide password');
                };
                const hide = () => {
                    input.type = 'password';
                    btn.classList.remove('is-revealing');
                    btn.setAttribute('aria-label', 'Show password');
                    btn.setAttribute('title', 'Show password');
                };
                btn.addEventListener('mouseenter', show);
                btn.addEventListener('mouseleave', hide);
                btn.addEventListener('focus', show);
                btn.addEventListener('blur', hide);
                btn.addEventListener('touchstart', (event) => { event.preventDefault(); show(); }, {passive: false});
                btn.addEventListener('touchend', hide);
                btn.addEventListener('touchcancel', hide);
            };
            document.querySelectorAll('input[type="password"]').forEach(enhance);
        })();
    </script>
    <?php
}

function slugify(string $value): string
{
    $value = strtolower(trim($value));
    // Replace non letter/digit with hyphens
    $value = preg_replace('~[^a-z0-9]+~', '-', $value) ?? '';
    $value = trim($value, '-');
    return $value !== '' ? $value : 'event';
}

function price_to_number($price): float
{
    if (is_numeric($price)) {
        return (float)$price;
    }
    if (!is_string($price)) {
        return 0.0;
    }
    if (preg_match('/(-?\\d+(?:\\.\\d{1,2})?)/', $price, $m)) {
        return (float)$m[1];
    }
    return 0.0;
}

function format_price($price): string
{
    $numeric = price_to_number($price);
    // If we have a number, format with currency; otherwise default to zero with currency.
    if ($numeric !== 0.0 || (is_string($price) && preg_match('/\\d/', $price))) {
        return '£' . number_format($numeric, 2);
    }
    return '£0.00';
}

function calendar_ride_type_setting_defaults(): array
{
    return [
        'calendar_ride_label_PR' => 'Pleasure Ride (PR)',
        'calendar_ride_label_VPR' => 'Vetted Pleasure Ride (VPR)',
        'calendar_ride_label_CTR' => 'Competitive Trail Ride (CTR)',
        'calendar_ride_label_ER' => 'Endurance Ride (ER)',
    ];
}

/** Expand calendar summaries without changing saved pricing names or codes. */
function calendar_ride_type_descriptions(array $classes, array $settings): array
{
    $labels = array_replace(calendar_ride_type_setting_defaults(), $settings);
    return array_map(static function (string $name) use ($labels): string {
        $key = 'calendar_ride_label_' . strtoupper(trim($name));
        return isset(calendar_ride_type_setting_defaults()[$key]) ? (string)$labels[$key] : $name;
    }, $classes);
}

function class_names_from_pricing_rows(array $rows): array
{
    $names = [];
    $seen = [];
    foreach ($rows as $row) {
        if (empty($row['enabled'])) {
            continue;
        }
        // This is a compact availability summary, not a price list.  A ride
        // type may have several pricing/recognition variants, but should be
        // shown once whenever any enabled option exists.
        $group = strtoupper(trim((string)($row['class_group'] ?? '')));
        $label = in_array($group, ['PR', 'VPR', 'CTR', 'ER'], true)
            ? $group
            : trim((string)($row['class_name'] ?? $row['class_code'] ?? ''));
        if ($label === '') {
            continue;
        }
        $key = strtolower($label);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $names[] = $label;
    }
    return $names;
}

function class_names_from_classes_offered($classesRaw): array
{
    $classesDecoded = json_decode((string)$classesRaw, true);
    if (is_array($classesDecoded) && $classesDecoded) {
        $names = [];
        $seen = [];
        foreach ($classesDecoded as $cls) {
            $label = trim((string)($cls['label'] ?? ($cls['code'] ?? '')));
            if ($label === '') {
                continue;
            }
            $key = strtolower($label);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = $label;
        }
        return $names;
    }
    if (!empty($classesRaw)) {
        return [(string)$classesRaw];
    }
    return [];
}

function roleToLevel(string $role): int
{
    return match ($role) {
        'developer' => 7,
        'superadmin' => 6,
        'admin' => 5,
        'manager' => 4,
        'organiser' => 3,
        'user' => 1,
        default => 0,
    };
}

/** A Developer is the technical owner role and inherits SuperAdmin access. */
function roleIsDeveloper(string $role): bool
{
    return strtolower(trim($role)) === 'developer';
}

function roleIsSuperadminOrDeveloper(string $role): bool
{
    return in_array(strtolower(trim($role)), ['developer', 'superadmin'], true);
}

function roleCanAccessAdmin(string $role): bool
{
    return in_array(strtolower(trim($role)), ['developer', 'superadmin', 'admin', 'manager', 'organiser'], true);
}

/** Access to the organiser workspace and its event-specific reports. */
function canAccessRideOrganiserEvent(array $user, array $event): bool
{
    $role = strtolower(trim((string)($user['role'] ?? '')));
    if (!roleCanAccessAdmin($role)) return false;
    if ($role !== 'organiser') return true;
    $userId = (int)($user['id'] ?? 0);
    return $userId > 0 && (int)($event['organiser_user_id'] ?? 0) === $userId;
}

function entry_components_summary(array $metadata, bool $paidOnly = false): string
{
    $components = $metadata['components'] ?? [];
    if (!$components || !is_array($components)) {
        return '';
    }
    $parts = [];
    foreach ($components as $comp) {
        $label = $comp['label'] ?? ($comp['name'] ?? 'Extra');
        $type = $comp['type'] ?? 'product';
        $price = $comp['price'] ?? 0;
        $inputKind = (string)($comp['input_kind'] ?? 'checkbox');
        $rawValue = $comp['value'] ?? '';
        $value = is_array($rawValue) ? '' : trim((string)$rawValue);
        $quantity = max(0, (int)($comp['quantity'] ?? ($inputKind === 'quantity' ? $value : 0)));
        if ($paidOnly) {
            $fallbackTotal = $type === 'product' ? price_to_number($price) * ($inputKind === 'quantity' ? $quantity : 1) : 0.0;
            if (in_array($inputKind, ['choice_single', 'choice_multiple'], true) && is_array($rawValue)) {
                $fallbackTotal = array_sum(array_map(static fn(array $choice): float => price_to_number($choice['price_adjustment'] ?? 0), $rawValue));
            }
            if (price_to_number($comp['line_total'] ?? $fallbackTotal) === 0.0) continue;
        }
        $suffix = '';
        if ($inputKind === 'quantity') {
            if ($quantity > 0) {
                $lineTotal = price_to_number($comp['line_total'] ?? ($quantity * price_to_number($price)));
                $suffix = ' x' . $quantity . ' (+' . format_price($lineTotal) . ')';
            }
        } elseif (in_array($inputKind, ['choice_single', 'choice_multiple'], true) && is_array($rawValue)) {
            $choices = array_map(static fn(array $choice): string => (string)($choice['label'] ?? ''), $rawValue);
            $choices = array_values(array_filter($choices, static fn(string $choice): bool => $choice !== ''));
            if ($choices) {
                $lineTotal = price_to_number($comp['line_total'] ?? 0);
                $suffix = ': ' . implode(' / ', $choices) . ($lineTotal !== 0.0 ? ' (' . ($lineTotal > 0 ? '+' : '−') . format_price(abs($lineTotal)) . ')' : '');
            }
        } elseif ($type === 'product' && price_to_number($price) !== 0.0) {
            $suffix = ' (+' . format_price($price) . ')';
        } elseif ($value !== '') {
            $suffix = ': ' . $value;
        }
        $parts[] = $label . $suffix;
    }
    return implode(', ', $parts);
}

/** Keep an existing entry's class visible and priced from its snapshot, even after withdrawal. */
function saved_entry_class_options(array $metadata,array $options,?float $storedPrice=null): array
{
    $code=trim((string)($metadata['class_code']??''));$label=trim((string)($metadata['class_label']??''));$id=(int)($metadata['pricing_row_id']??0);
    if($code===''&&$label==='')return $options;
    $match=null;
    foreach($options as $index=>$option){
        $same=$id>0?(int)($option['pricing_row_id']??$option['row_id']??0)===$id:($code!==''&&(string)($option['code']??'')===$code&&(!isset($metadata['is_member_price'])||!empty($metadata['is_member_price'])===!empty($option['is_member_price'])));
        if($same){$match=$index;break;}
    }
    $saved=$match!==null?$options[$match]:[];
    $base=array_key_exists('base_price',$metadata)?price_to_number($metadata['base_price']):($storedPrice!==null?max(0,$storedPrice-price_to_number($metadata['components_total']??0)-price_to_number($metadata['late_entry_fee']??0)):price_to_number($saved['price_raw']??$saved['price']??0));
    $saved=array_replace($saved,['value'=>$id>0?(string)$id:($code?:$label),'pricing_row_id'=>$id?:null,'row_id'=>$id,'code'=>$code?:$label,'label'=>$label?:$code,'price_raw'=>$base,'price'=>format_price($base)]);
    foreach(['is_member_price','is_junior_ride','class_group','rider_eligibility'] as $field)if(array_key_exists($field,$metadata))$saved[$field]=$metadata[$field];
    if($match!==null)unset($options[$match]);
    array_unshift($options,$saved);return array_values($options);
}

/**
 * @return array<int, array{name:string,ticket:string,choices:array<int,string>,ticket_price:?float,total:?float}>
 */
function attendee_booking_details(array $metadata): array
{
    $attendees = $metadata['attendees'] ?? [];
    if (!is_array($attendees)) {
        return [];
    }
    $details = [];
    foreach ($attendees as $attendee) {
        if (!is_array($attendee)) {
            continue;
        }
        $name = trim((string)($attendee['name'] ?? trim((string)($attendee['first_name'] ?? '') . ' ' . (string)($attendee['last_name'] ?? ''))));
        $ticket = trim((string)($attendee['ticket']['label'] ?? ''));
        $choices = [];
        foreach ((array)($attendee['components'] ?? []) as $component) {
            if (!is_array($component)) {
                continue;
            }
            $selected = [];
            foreach ((array)($component['value'] ?? []) as $choice) {
                if (is_array($choice) && trim((string)($choice['label'] ?? '')) !== '') {
                    $selected[] = trim((string)$choice['label']);
                }
            }
            if ($selected) {
                $choices[] = trim((string)($component['label'] ?? 'Choice')) . ': ' . implode(', ', $selected);
            }
        }
        $dietary = is_string($attendee['dietary_requirements'] ?? null) ? trim($attendee['dietary_requirements']) : '';
        if ($dietary !== '') $choices[] = 'Dietary requirements: ' . $dietary;
        $details[] = ['name' => $name !== '' ? $name : 'Attendee', 'ticket' => $ticket, 'dietary_requirements'=>$dietary, 'choices' => $choices,
            'ticket_price'=>isset($attendee['ticket']['price'])?price_to_number($attendee['ticket']['price']):null,
            'total'=>isset($attendee['total'])?price_to_number($attendee['total']):null];
    }
    return $details;
}

/** Render only saved attendee snapshots; historical bookings never consult today's menus. */
function attendee_booking_summary_lines(array $metadata): array
{
    $lines=[];
    foreach(attendee_booking_details($metadata) as $attendee){
        $line=$attendee['name'].($attendee['ticket']!==''?' — '.$attendee['ticket']:'');
        if($attendee['ticket_price']!==null)$line.=' ('.format_price($attendee['ticket_price']).')';
        if($attendee['choices'])$line.=' · '.implode('; ',$attendee['choices']);
        if($attendee['total']!==null)$line.=' · Total '.format_price($attendee['total']);
        $lines[]=$line;
    }
    return $lines;
}
function render_attendee_booking_summary(array $metadata): string
{
    $lines=attendee_booking_summary_lines($metadata);if(!$lines)return '';
    return '<ul class="list-unstyled small mt-2 mb-2">'.implode('',array_map(static fn($line)=>'<li class="mb-1">'.h($line).'</li>',$lines)).'</ul>';
}

function format_display_date($value, string $fallback = '—', string $format = 'd M Y'): string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format($format);
    }
    if ($value === null) {
        return $fallback;
    }
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
        $ts = (int)$value;
        if ($ts <= 0) {
            return $fallback;
        }
        return date($format, $ts);
    }
    $raw = trim((string)$value);
    if ($raw === '') {
        return $fallback;
    }
    // Be more strict for common DB formats first (avoids locale/strtotime edge cases).
    // UX: date display must be consistent across the app.
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $raw);
    if ($dt instanceof DateTimeImmutable) {
        return $dt->format($format);
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return $fallback;
    }
    return date($format, $ts);
}

/** UK numeric dates for admin displays; keep storage and input values in ISO format. */
function admin_display_date($value, string $fallback = '—'): string
{
    return format_display_date($value, $fallback, 'd/m/Y');
}

function admin_display_datetime($value, string $fallback = '—'): string
{
    if ($value === null || (is_string($value) && trim($value) === '')) return $fallback;
    try {
        if ($value instanceof DateTimeInterface) {
            $date = DateTimeImmutable::createFromInterface($value);
        } elseif (is_int($value) || (is_string($value) && ctype_digit($value))) {
            if ((int)$value <= 0) return $fallback;
            $date = new DateTimeImmutable('@' . $value);
        } else {
            // Application database datetimes are UK-local unless an offset is supplied.
            $date = new DateTimeImmutable((string)$value, app_local_timezone());
        }
        return $date->setTimezone(app_local_timezone())->format('d/m/Y H:i:s T');
    } catch (Exception $e) {
        return $fallback;
    }
}

function app_local_timezone(): DateTimeZone
{
    static $timezone = null;
    if (!$timezone instanceof DateTimeZone) {
        $timezone = new DateTimeZone('Europe/London');
    }
    return $timezone;
}

function app_local_datetime(string $value = 'now'): DateTimeImmutable
{
    return new DateTimeImmutable($value, app_local_timezone());
}

function format_display_datetime($value, string $fallback = '—', string $format = 'd M Y H:i:s'): string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format($format);
    }
    if ($value === null) {
        return $fallback;
    }
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
        $ts = (int)$value;
        if ($ts <= 0) {
            return $fallback;
        }
        return date($format, $ts);
    }
    $raw = trim((string)$value);
    if ($raw === '') {
        return $fallback;
    }
    // Common DB datetime format.
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);
    if ($dt instanceof DateTimeImmutable) {
        return $dt->format($format);
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return $fallback;
    }
    return date($format, $ts);
}

function table_column_exists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE :col");
        $stmt->execute([':col' => $column]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function table_index_exists(PDO $pdo, string $table, string $index): bool
{
    try {
        $stmt = $pdo->prepare("SHOW INDEX FROM `$table` WHERE Key_name = :idx");
        $stmt->execute([':idx' => $index]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function table_index_on_column_exists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare("SHOW INDEX FROM `$table` WHERE Column_name = :col");
        $stmt->execute([':col' => $column]);
        return (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function table_index_count(PDO $pdo, string $table): int
{
    try {
        $rows = $pdo->query("SHOW INDEX FROM `$table`")->fetchAll() ?: [];
        $names = [];
        foreach ($rows as $row) {
            $name = (string)($row['Key_name'] ?? '');
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        return count($names);
    } catch (PDOException $e) {
        return 0;
    }
}
