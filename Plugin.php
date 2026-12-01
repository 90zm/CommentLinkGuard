<?php
namespace TypechoPlugin\CommentLinkGuard;

use Typecho\Db;
use Typecho\Plugin as TCPlugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Radio;
use Typecho\Widget\Helper\Form\Element\Text;
use Typecho\Widget\Helper\Form\Element\Textarea;
use Widget\Archive;
use Widget\Base\Comments as BaseComments;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * CommentLinkGuard
 *
 * 只给「最近 N 天内已有通过审核的普通评论」的网址保留评论昵称外链。
 * 实现方式：挂载 Widget\Base\Comments::filter，在数据层把不合格的 url 置空，
 * Typecho 的 author(true) 就会自动降级为纯文本昵称。
 * 另有一条输出缓冲兜底链路，处理主题自己手写 <a href> 的情况。
 *
 * @package CommentLinkGuard
 * @author OpenAI
 * @version 0.3.0
 * @link https://90zm.net/
 */
class Plugin implements PluginInterface
{
    const VERSION = '0.3.0';
    const PLUGIN_NAME = 'CommentLinkGuard';

    /** @var bool 输出缓冲是否已开启 */
    private static $started = false;

    /** @var array|null 插件配置缓存 */
    private static $options = null;

    /** @var array|null 允许放行的网址 => 最近通过时间 */
    private static $allowed = null;

    /** @var string|null 本站域名 */
    private static $siteHost = null;

    /** @var bool 查询数据库是否失败 */
    private static $dbError = false;

    /** @var array 按昵称和网址记录注册用户豁免，冲突时不使用豁免 */
    private static $registeredLinks = array();

    /** @var int 统计：检查过的评论数 */
    private static $statTotal = 0;

    /** @var int 统计：判定为不合规的评论数 */
    private static $statBlocked = 0;

    /** @var int 统计：输出过滤实际改写的外链数 */
    private static $statRewritten = 0;

    /**
     * 评论区内的昵称区域
     */
    private static $strongNameClasses = array(
        'comment-author', 'commentator', 'comment-name', 'comment-user',
        'comment-nickname', 'author-name', 'fn', 'user-name',
    );

    /**
     * 弱特征：只有在评论区内部才算昵称区域
     */
    private static $weakNameClasses = array(
        'name', 'nickname', 'author', 'username', 'uname', 'c-fn', 'title',
    );

    /**
     * 评论区容器
     */
    private static $scopeClasses = array(
        'comment', 'comments', 'comment-list', 'commentlist', 'respond',
        'comment-respond', 'comment-container', 'comment-wrap', 'comment-box', 'comment-body', 'comment-item',
    );

    /**
     * 排除区：评论正文、回复按钮、时间等，绝不动这里的外链
     */
    private static $excludeClasses = array(
        'comment-content', 'comment-text', 'comment-reply', 'comment-date',
        'comment-time', 'comment-footer', 'comment-excerpt', 'entry-content',
        'post-content', 'article-content', 'markdown', 'reply', 'respond',
    );

    /* ------------------------------------------------------------------ */
    /* 生命周期                                                            */
    /* ------------------------------------------------------------------ */

    public static function activate()
    {
        // 主链路：评论行数据过滤（覆盖前台渲染与 AJAX 加载的评论）
        TCPlugin::factory(BaseComments::class)->filter = array(self::class, 'filterComment');

        // 兜底链路：模板渲染前开启输出缓冲，处理主题手写 <a href> 的情况
        TCPlugin::factory(Archive::class)->beforeRender = array(self::class, 'beginBuffer');
        TCPlugin::factory(Archive::class)->footer = array(self::class, 'debugFooter');

        return \_t('CommentLinkGuard 已启用：不合格的评论网址不再输出为昵称外链。');
    }

    public static function deactivate()
    {
        return true;
    }

    public static function config(Form $form)
    {
        $days = new Text(
            'days',
            null,
            '30',
            \_t('有效期（天）'),
            \_t('该网址最近 N 天内有「已通过」的普通评论时才保留外链。填 0 表示不限时间。支持 0–36500 的整数。')
        );
        $form->addInput($days);

        $mode = new Radio(
            'mode',
            array(
                'strip' => \_t('去除链接，只保留昵称文本（推荐）'),
                'nofollow' => \_t('保留链接，但强制 rel="external nofollow"（需开启输出过滤）'),
            ),
            'strip',
            \_t('不合规网址的处理方式')
        );
        $form->addInput($mode);

        $allowRegistered = new Radio(
            'allowRegistered',
            array('1' => \_t('是'), '0' => \_t('否')),
            '0',
            \_t('注册用户豁免'),
            \_t('已登录用户（authorId > 0）填写的网址无条件保留。')
        );
        $form->addInput($allowRegistered);

        $allowInternal = new Radio(
            'allowInternal',
            array('1' => \_t('是'), '0' => \_t('否')),
            '0',
            \_t('站内链接豁免'),
            \_t('指向本站域名的链接无条件保留。')
        );
        $form->addInput($allowInternal);

        $whitelist = new Textarea(
            'whitelist',
            null,
            '',
            \_t('额外放行名单'),
            \_t('每行一个，可写域名（example.com，含所有子域名）或完整网址（按归一化后的完整网址匹配）。黑名单优先。')
        );
        $form->addInput($whitelist);

        $blacklist = new Textarea(
            'blacklist',
            null,
            '',
            \_t('强制去除名单'),
            \_t('每行一个，可写域名或网址。命中后无论是否有通过记录都去掉链接，优先级最高。')
        );
        $form->addInput($blacklist);

        $bufferFilter = new Radio(
            'bufferFilter',
            array('1' => \_t('是'), '0' => \_t('否')),
            '1',
            \_t('启用输出兜底过滤'),
            \_t('主题若没有用 $comments->author(true) 而是手写 &lt;a href&gt;，主链路拦不住。开启后会在页面输出前再做一次 DOM 过滤；未发现可改写内容时原样输出，不会改动页面。')
        );
        $form->addInput($bufferFilter);

        $nameSelectors = new Textarea(
            'nameSelectors',
            null,
            '',
            \_t('兜底过滤：额外昵称区域 class'),
            \_t('逗号分隔。仅当你的主题昵称容器 class 不在默认列表里时才需要填写，例如：my-name, c-author')
        );
        $form->addInput($nameSelectors);

        $debug = new Radio(
            'debug',
            array('1' => \_t('是'), '0' => \_t('否')),
            '0',
            \_t('调试模式'),
            \_t('开启后查看网页源码末尾可以看到处理了多少条评论、拦截了多少条。')
        );
        $form->addInput($debug);
    }

    public static function personalConfig(Form $form)
    {
    }

    /* ------------------------------------------------------------------ */
    /* 主链路：评论行数据过滤                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Widget\Base\Comments::filter 回调
     *
     * 签名由 Typecho 决定：filter($row, $widget)
     *
     * @param array $row
     * @param mixed $widget
     * @return array
     */
    public static function filterComment(array $row, $widget = null)
    {
        if (self::isBackendContext($widget) || ($row['type'] ?? 'comment') !== 'comment') {
            return $row;
        }

        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return $row;
        }

        self::$statTotal++;
        $registered = self::optBool('allowRegistered') && (int) ($row['authorId'] ?? 0) > 0;
        $decision = self::decide($url, $registered);
        if (self::optBool('allowRegistered') && self::canRewriteOutput()) {
            $identity = self::linkIdentity($url, (string) ($row['author'] ?? ''));
            self::$registeredLinks[$identity] = ($decision === 'allow' && $registered)
                && (self::$registeredLinks[$identity] ?? true);
        }
        if ($decision === 'allow') {
            return $row;
        }

        self::$statBlocked++;
        if ($decision === 'strip' || !self::canRewriteOutput()) {
            $row['url'] = '';
        }

        return $row;
    }

    /**
     * 判断当前是否处于后台 / 提交流程
     *
     * @param mixed $widget
     * @return bool
     */
    private static function isBackendContext($widget)
    {
        if (defined('__TYPECHO_ADMIN__') && __TYPECHO_ADMIN__) {
            return true;
        }

        if (!is_object($widget)) {
            return false;
        }

        $class = strtolower(get_class($widget));
        foreach (array('admin', 'feedback', '\\edit', 'edit\\') as $needle) {
            if (false !== strpos($class, $needle)) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------ */
    /* 兜底链路：输出缓冲过滤                                              */
    /* ------------------------------------------------------------------ */

    public static function beginBuffer(...$args)
    {
        if (self::$started || (!self::canRewriteOutput() && !self::optBool('debug'))) {
            return;
        }

        self::$started = ob_start(array(self::class, 'filterOutput'));
    }

    private static function canRewriteOutput()
    {
        return self::optBool('bufferFilter', true) && class_exists(\DOMDocument::class);
    }

    public static function filterOutput($html, $phase = 0)
    {
        if (!is_string($html) || !self::looksLikeHtml($html)) {
            return $html;
        }

        if (self::canRewriteOutput() && stripos($html, 'href') !== false
            && (stripos($html, 'comment') !== false || stripos($html, 'respond') !== false)) {
            try {
                $html = self::domFilter($html) ?? $html;
            } catch (\Throwable $e) {
                // 保留页面输出，避免兜底解析错误导致整页无法访问。
            }
        }

        if (self::optBool('debug') && ($phase === 0 || ($phase & PHP_OUTPUT_HANDLER_FINAL))) {
            $html .= self::debugComment();
        }

        return $html;
    }

    private static function looksLikeHtml($html)
    {
        $head = ltrim($html);
        if ($head === '') {
            return false;
        }

        $first = $head[0];
        if ($first !== '<') {
            return false;
        }

        // RSS / Atom 不参与过滤
        if (0 === stripos($head, '<?xml') || 0 === stripos($head, '<rss') || 0 === stripos($head, '<feed')) {
            return false;
        }

        return false !== strpos($html, '>');
    }

    /**
     * 用 DOM 定位评论昵称区域的外链并改写。
     * 没有任何命中时返回 null，调用方会原样输出，避免不必要的 DOM 往返。
     *
     * @param string $html
     * @return string|null
     */
    private static function domFilter($html)
    {

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $fullDocument = (bool) preg_match('~<(?:!doctype\s+html|html[\s>]|head[\s>]|body[\s>])~i', $html);
        $input = $fullDocument ? $html : '<div>' . $html . '</div>';
        try {
            $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $input,
                LIBXML_NONET | LIBXML_HTML_NODEFDTD | ($fullDocument ? 0 : LIBXML_HTML_NOIMPLIED));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (!$ok) {
            return null;
        }

        $xpath = new \DOMXPath($doc);
        $anchors = $xpath->query('//a[@href]');
        if (!$anchors || $anchors->length < 1) {
            return null;
        }

        $changed = false;
        foreach (iterator_to_array($anchors) as $a) {
            if (trim($a->textContent) === '' || !self::isAuthorAnchor($a)) {
                continue;
            }

            $href = $a->getAttribute('href');
            $registered = self::$registeredLinks[self::linkIdentity($href, $a->textContent)] ?? false;
            $decision = self::decide($href, $registered);
            if ($decision === 'allow') {
                continue;
            }

            if ($decision === 'nofollow') {
                $rel = trim($a->getAttribute('rel'));
                $tokens = preg_split('~\s+~', strtolower($rel), -1, PREG_SPLIT_NO_EMPTY);
                $missing = array_diff(array('external', 'nofollow'), $tokens);
                if (!$missing) {
                    continue;
                }
                $a->setAttribute('rel', trim($rel . ' ' . implode(' ', $missing)));
            } else {
                $parent = $a->parentNode;
                if (!$parent) {
                    continue;
                }
                while ($a->firstChild) {
                    $parent->insertBefore($a->firstChild, $a);
                }
                $parent->removeChild($a);
            }
            $changed = true;
            self::$statRewritten++;
        }

        if (!$changed) {
            return null;
        }

        foreach (iterator_to_array($doc->childNodes) as $node) {
            if ($node->nodeType === XML_PI_NODE && strtolower($node->nodeName) === 'xml') {
                $doc->removeChild($node);
            }
        }

        if ($fullDocument) {
            return $doc->saveHTML() ?: null;
        }

        $output = '';
        foreach ($doc->documentElement->childNodes as $node) {
            $output .= $doc->saveHTML($node);
        }
        return $output;
    }

    /**
     * 判断一个 <a> 是否位于评论昵称区域
     *
     * @param \DOMElement $a
     * @return bool
     */
    private static function isAuthorAnchor(\DOMElement $a)
    {
        $node = $a;
        $depth = 0;
        $inScope = false;
        $strongHit = false;
        $weakHit = false;

        while ($node instanceof \DOMElement && $depth < 15) {
            if (self::classHits($node, self::$excludeClasses)) {
                return false;
            }

            if (preg_match('~^(?:comments|(?:li-)?comment-\d+)$~i', $node->getAttribute('id'))) {
                $inScope = true;
            }

            if (self::classHits($node, self::$scopeClasses)) {
                $inScope = true;
            }

            if (!$strongHit && (self::classHits($node, self::nameClasses()) || strtolower($node->nodeName) === 'cite')) {
                $strongHit = true;
            }

            if (!$weakHit && self::classHits($node, self::$weakNameClasses)) {
                $weakHit = true;
            }

            $node = $node->parentNode;
            $depth++;
        }

        return $inScope && ($strongHit || $weakHit);
    }

    private static function classHits(\DOMElement $node, array $needles)
    {
        $class = (string) $node->getAttribute('class');
        if ($class === '') {
            return false;
        }

        $class = self::lower($class);
        $tokens = preg_split('~\s+~', $class);
        if (!$tokens) {
            return false;
        }

        return (bool) array_intersect($tokens, $needles);
    }

    /**
     * 默认昵称 class + 用户在后台额外填写的
     *
     * @return array
     */
    private static function nameClasses()
    {
        static $merged = null;
        if (null !== $merged) {
            return $merged;
        }

        $merged = self::$strongNameClasses;

        $extra = trim((string) self::opt('nameSelectors', ''));
        if ($extra !== '') {
            foreach (preg_split('~[,，\s]+~u', $extra) as $item) {
                $item = self::lower(trim($item, ". \t\n\r\0\x0B"));
                if ($item !== '') {
                    $merged[] = $item;
                }
            }
        }

        return $merged;
    }

    /* ------------------------------------------------------------------ */
    /* 判定逻辑                                                            */
    /* ------------------------------------------------------------------ */

    private static function decide($url, $registered = false)
    {
        $parts = self::parseUrl($url);
        if ($parts === null) {
            return 'strip';
        }

        if (self::listHits('blacklist', $parts)) {
            return 'strip';
        }

        if ($registered || self::listHits('whitelist', $parts)) {
            return 'allow';
        }

        $site = self::siteHost();
        if (self::optBool('allowInternal') && self::domainMatches($parts['host'], $site)) {
            return 'allow';
        }

        $map = self::allowedMap();
        if (isset($map[$parts['key']])) {
            return 'allow';
        }

        return !self::$dbError && self::opt('mode') === 'nofollow' ? 'nofollow' : 'strip';
    }

    private static function domainMatches($host, $domain)
    {
        return $domain !== '' && ($host === $domain
            || substr($host, -strlen($domain) - 1) === '.' . $domain);
    }

    private static function listHits($option, array $parts)
    {
        static $lists = array();
        if (!isset($lists[$option])) {
            $lists[$option] = array();
            foreach (preg_split('~\R~', (string) self::opt($option, '')) as $line) {
                $line = trim($line);
                $entry = self::parseUrl($line, true);
                if ($entry !== null) {
                    $entry['domainOnly'] = !preg_match('~[/:?#]~', $line);
                    $lists[$option][] = $entry;
                }
            }
        }

        foreach ($lists[$option] as $entry) {
            if ($entry['domainOnly'] ? self::domainMatches($parts['host'], $entry['host'])
                : $parts['key'] === $entry['key']) {
                return true;
            }
        }
        return false;
    }

    /**
     * 一次性取出有效期内通过的评论网址，避免每条评论查一次库
     *
     * @return array|null null 表示查询失败
     */
    private static function allowedMap()
    {
        if (self::$allowed !== null || self::$dbError) {
            return self::$allowed;
        }

        $rawDays = (string) self::opt('days', '30');
        $days = ctype_digit($rawDays) && (float) $rawDays <= 36500 ? (int) $rawDays : 30;
        $now = time();
        $cut = $days === 0 ? 0 : max(0, $now - $days * 86400);
        $cursor = 0;
        $batchSize = 1000;
        $allowed = array();

        try {
            $db = Db::get();
            do {
                $rows = $db->fetchAll(
                    $db->select('coid', 'url')
                        ->from('table.comments')
                        ->where('status = ?', 'approved')
                        ->where('type = ?', 'comment')
                        ->where('url <> ?', '')
                        ->where('created >= ?', $cut)
                        ->where('created <= ?', $now)
                        ->where('coid > ?', $cursor)
                        ->order('coid', Db::SORT_ASC)
                        ->limit($batchSize)
                );

                foreach ($rows as $row) {
                    $cursor = (int) $row['coid'];
                    $parts = self::parseUrl($row['url']);
                    if ($parts !== null) {
                        $allowed[$parts['key']] = true;
                    }
                }
            } while (count($rows) === $batchSize);
        } catch (\Throwable $e) {
            self::$dbError = true;
            return null;
        }

        self::$allowed = $allowed;
        return self::$allowed;
    }

    private static function parseUrl($url, $allowBareHost = false)
    {
        $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $url)) {
            return null;
        }

        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        } elseif ($allowBareHost && !preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
            $url = 'https://' . $url;
        }

        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP);
        if (!$ip && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        $host = preg_replace('~^www\.~', '', $host);
        $port = $parts['port'] ?? null;
        $authority = $host;
        if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $authority .= ':' . $port;
        }

        $path = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return array('host' => $host, 'key' => $authority . $path . $query);
    }

    private static function linkIdentity($url, $author)
    {
        $name = trim(html_entity_decode($author, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim($url) . "\0" . $name;
    }

    private static function siteHost()
    {
        if (null !== self::$siteHost) {
            return self::$siteHost;
        }

        self::$siteHost = '';
        try {
            $options = \Utils\Helper::options();
            $parts = self::parseUrl($options->siteUrl);
            self::$siteHost = $parts['host'] ?? '';
        } catch (\Throwable $e) {
            self::$siteHost = '';
        }

        return self::$siteHost;
    }

    private static function lower($str)
    {
        return function_exists('mb_strtolower') ? mb_strtolower($str, 'UTF-8') : strtolower($str);
    }

    private static function opt($key, $default = null)
    {
        $options = self::loadOptions();

        return array_key_exists($key, $options) ? $options[$key] : $default;
    }

    private static function optBool($key, $default = false)
    {
        $value = self::opt($key, null);

        if ($value === null || $value === '') {
            return (bool) $default;
        }

        if (is_array($value)) {
            return !empty($value);
        }

        return (bool) $value;
    }

    private static function loadOptions()
    {
        if (null !== self::$options) {
            return self::$options;
        }

        self::$options = array(
            'days' => '30',
            'mode' => 'strip',
            'allowRegistered' => false,
            'allowInternal' => false,
            'whitelist' => '',
            'blacklist' => '',
            'bufferFilter' => true,
            'nameSelectors' => '',
            'debug' => false,
        );

        try {
            $config = \Utils\Helper::options()->plugin(self::PLUGIN_NAME);
        } catch (\Throwable $e) {
            $config = null;
        }

        if ($config) {
            foreach (array_keys(self::$options) as $key) {
                try {
                    $value = $config->{$key};
                } catch (\Throwable $e) {
                    continue;
                }

                if ($value !== null && $value !== '' && $value !== array()) {
                    self::$options[$key] = $value;
                }
            }
        }

        return self::$options;
    }

    public static function debugFooter(...$args)
    {
        if (!self::$started && self::optBool('debug')) {
            echo self::debugComment();
        }
    }

    private static function debugComment()
    {
        return "\n<!-- CommentLinkGuard " . self::VERSION
            . ' | checked=' . self::$statTotal
            . ' | blocked=' . self::$statBlocked
            . ' | rewritten=' . self::$statRewritten
            . ' | approvedUrls=' . count(self::$allowed ?? array())
            . (self::$dbError ? ' | DB_ERROR' : '')
            . (!class_exists(\DOMDocument::class) ? ' | DOM_UNAVAILABLE' : '')
            . " -->\n";
    }
}
