<?php
/** Minimal cookie-jar HTTP client for driving the REAL WHMCS admin area (PHP built-in server). Test-only. */
class Ui
{
    public $jar;
    public $base;

    public function __construct(string $base = 'http://127.0.0.1:8088')
    {
        $this->base = $base;
        $this->jar = tempnam(sys_get_temp_dir(), 'mdbsui');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function req(string $method, string $path, ?array $fields = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => 'mdbs-ui-test/1.0']);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields ?? []));
        }
        $raw = (string) curl_exec($ch);
        $info = curl_getinfo($ch);
        curl_close($ch);
        $hs = (int) $info['header_size'];
        return ['status' => (int) $info['http_code'], 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs), 'url' => (string) $info['url']];
    }

    public function get(string $p, bool $follow = true): array
    {
        return $this->req('GET', $p, null, $follow);
    }

    public function post(string $p, array $fields, bool $follow = true): array
    {
        return $this->req('POST', $p, $fields, $follow);
    }

    public static function token(string $html): string
    {
        if (preg_match('/name="token"\s+value="([^"]+)"/', $html, $m) || preg_match('/value="([^"]+)"\s+name="token"/', $html, $m) || preg_match('/[?&]token=([a-f0-9]{20,})/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    /** Hidden/prefilled fields of the POST form that contains the input name=do value=$do. */
    public static function form(string $html, string $do): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        foreach ($dom->getElementsByTagName('form') as $form) {
            $fields = [];
            $hit = false;
            foreach ($form->getElementsByTagName('input') as $in) {
                $n = $in->getAttribute('name');
                if ($n === '') {
                    continue;
                }
                $type = strtolower($in->getAttribute('type'));
                if (in_array($type, ['checkbox', 'radio'], true) && !$in->hasAttribute('checked')) {
                    continue;
                }
                $fields[$n] = $in->getAttribute('value');
                if ($n === 'do' && $in->getAttribute('value') === $do) {
                    $hit = true;
                }
            }
            foreach ($form->getElementsByTagName('textarea') as $ta) {
                $fields[$ta->getAttribute('name')] = $ta->textContent;
            }
            if ($hit) {
                return $fields;
            }
        }
        return [];
    }

    public function login(string $user, string $pass): array
    {
        $r = $this->get('/admin/login.php');
        return $this->post('/admin/dologin.php', ['username' => $user, 'password' => $pass, 'token' => self::token($r['body'])]);
    }
}