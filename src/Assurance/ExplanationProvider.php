<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/** Transport boundary, only accessible through ExplanationService's input projection. */
trait ExplanationProvider
{
    private const OUTPUT_LIMIT = 8192;
    private const BODY_LIMIT = 65536;
    private const RESPONSE_LIMIT = 262144;

    private function authorise(array &$meta): bool
    {
        $testing = getenv('TIVOLI_TEST_MODE');
        if ($meta['adapter']==='synthetic') {
            if ($testing!=='1') return false;
            $meta['model'] = 'synthetic-v1';
            $meta['cost_usd_micros'] = 0;
            $meta['cost_basis'] = 'synthetic';
            return true;
        }
        $model = $this->config['model'] ?? '';
        if ($meta['adapter']!=='openai' || $testing!=='0' || ($this->config['approved']??false)!==true
            || !is_string($model) || !preg_match('/^gpt-[0-9]{1,2}(?:\.[0-9]{1,2})?(?:-mini|-nano)?-\d{4}-\d{2}-\d{2}$/D',$model)
            || getenv('TIVOLI_ASSURANCE_APPROVED_MODEL')!==$model || !extension_loaded('curl')
            || PHP_INT_SIZE<8 || isset($this->config['synthetic_reply'])) return false;
        foreach (['input_usd_micros_per_million','output_usd_micros_per_million','max_cost_usd_micros'] as $name) {
            $value = $this->config[$name] ?? null;
            if (!is_int($value) || $value<=0 || $value>1000000000) return false;
        }
        $meta['model'] = $model;
        return true;
    }

    private function estimate(int $input, int $output): int
    {
        // Prices in millionths of a US dollar per million tokens, rounded up once.
        return intdiv($input*$this->config['input_usd_micros_per_million']
            + $output*$this->config['output_usd_micros_per_million'] + 999999,1000000);
    }

    private function recordUsage(mixed $usage, array &$meta): void
    {
        if (!is_array($usage)) throw new InvalidArgumentException();
        foreach (['input_tokens'=>self::BODY_LIMIT+4096,'output_tokens'=>self::OUTPUT_LIMIT] as $key=>$limit) {
            $count = $usage[$key] ?? null;
            if (!is_int($count) || $count<0 || $count>$limit) throw new InvalidArgumentException();
            $meta[$key] = $count;
        }
        if ($meta['adapter']==='openai') {
            $meta['cost_usd_micros'] = $this->estimate($meta['input_tokens'],$meta['output_tokens']);
            $meta['cost_basis'] = 'estimated_uncached';
            if ($meta['cost_usd_micros']>$this->config['max_cost_usd_micros']) throw new InvalidArgumentException();
        }
    }

    private function invoke(array $request, array &$meta): ?array
    {
        $body = json_encode($request,JSON_THROW_ON_ERROR);
        if (strlen($body)>self::BODY_LIMIT) return null;
        if ($meta['adapter']==='synthetic') {
            $meta['attempts'] = 1;
            return $this->synthetic($request);
        }
        // Reserve conservatively for one call. No automatic retries after timeout.
        $bound = $this->estimate(strlen($body)+4096,self::OUTPUT_LIMIT);
        $meta['estimated_ceiling_usd_micros'] = $bound;
        if ($bound>$this->config['max_cost_usd_micros']) return null;
        $key = getenv('TIVOLI_ASSURANCE_API_KEY');
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{20,512}$/D',$key)) return null;
        $response = '';
        $handle = curl_init('https://api.openai.com/v1/responses');
        if ($handle===false) throw new RuntimeException();
        try {
            $ok = curl_setopt_array($handle,[
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$key],
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>15,
                CURLOPT_WRITEFUNCTION=>static function($ch, string $part) use (&$response): int {
                    if (strlen($response)+strlen($part)>self::RESPONSE_LIMIT) return 0;
                    $response .= $part;
                    return strlen($part);
                },
            ]);
            if (!$ok) throw new RuntimeException();
            $meta['attempts'] = 1;
            if (curl_exec($handle)===false || curl_getinfo($handle,CURLINFO_RESPONSE_CODE)!==200) {
                throw new RuntimeException();
            }
        } finally {
            curl_close($handle);
        }
        $decoded = json_decode($response,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new InvalidArgumentException();
        return $decoded;
    }

    private function synthetic(array $request): array
    {
        $reply = $this->config['synthetic_reply'] ?? null;
        if ($reply!==null) {
            if (PHP_SAPI!=='cli' || !$reply instanceof Closure) throw new InvalidArgumentException();
            return $reply($request);
        }
        $items = [];
        foreach (json_decode($request['input'],true,16,JSON_THROW_ON_ERROR) as $p) {
            $items[] = ['id'=>$p['id'],'basis'=>$p['rule'],'uncertainty'=>'scope','check'=>'original'];
        }
        return [
            'model'=>$request['model'],'status'=>'completed','usage'=>['input_tokens'=>0,'output_tokens'=>0],
            'output'=>[['type'=>'message','role'=>'assistant','status'=>'completed','content'=>[
                ['type'=>'output_text','text'=>json_encode(['items'=>$items],JSON_THROW_ON_ERROR)],
            ]]],
        ];
    }
}
