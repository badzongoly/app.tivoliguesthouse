<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Optional, read-only explanations for a complete, authorised report.
 * The caller owns access checks, snapshot freshness and durable run logging.
 */
final class ExplanationService
{
    use ExplanationProvider;

    private const PROMPT_VERSION = 'assurance-choice-1';

    public function __construct(private readonly array $config = []) {}

    /** Safe to journal before an attempt. Never loads the provider key, invokes a hook or starts I/O. */
    public function planned(string $status): array
    {
        if (!in_array($status,['incomplete','retry','stale','pending','disabled','blocked'],true)) {
            throw new InvalidArgumentException('Invalid explanation plan status.');
        }
        $mode = $this->config['mode'] ?? 'off';
        $meta = [
            'adapter'=>in_array($mode, ['off','synthetic','openai'], true) ? $mode : 'unknown',
            'model'=>null, 'prompt_version'=>self::PROMPT_VERSION, 'validation'=>'skipped',
            'profiles'=>0, 'attempts'=>0, 'input_tokens'=>null, 'output_tokens'=>null,
            'cost_usd_micros'=>null, 'cost_basis'=>'unknown', 'max_cost_usd_micros'=>null, 'elapsed_ms'=>0,
        ];
        if ($this->authorise($meta)) {
            $meta['max_cost_usd_micros'] = $mode==='synthetic' ? 0 : $this->config['max_cost_usd_micros'];
        } elseif ($status==='pending') {
            $status = $mode==='off' ? 'disabled' : 'blocked';
        }
        return ['status'=>$status, 'items'=>[], 'meta'=>$meta];
    }

    public function explain(array $findings): array
    {
        $start = hrtime(true);
        $plan = $this->planned('pending');
        $meta = $plan['meta'];
        $finish = static function(string $status, array $items=[]) use (&$meta,$start): array {
            $meta['elapsed_ms'] = intdiv(hrtime(true)-$start, 1000000);
            return compact('status','items','meta');
        };
        if ($plan['status']==='disabled') return $finish('disabled');
        if (!$findings) return $finish('empty');
        if ($plan['status']!=='pending') return $finish('blocked');

        try {
            [$profiles,$aliases] = $this->profiles($findings);
            $meta['profiles'] = count($profiles);
            $request = $this->request($meta['model'],$profiles);
            $reply = $this->invoke($request,$meta);
            if ($reply===null) return $finish('blocked');
            $notes = $this->validate($reply,$profiles,$meta);
            $items = [];
            foreach ($aliases as $key=>$id) $items[$key] = $notes[$id];
            $meta['validation'] = 'passed';
            return $finish('ready',$items);
        } catch (InvalidArgumentException|JsonException) {
            $meta['validation'] = 'rejected';
            return $finish('invalid');
        } catch (Throwable) {
            // No raw provider error, request data, or model content reaches the report.
            $meta['validation'] = 'unavailable';
            return $finish('unavailable');
        }
    }

    /** One temporary token per distinct profile, with all original keys retained locally. */
    private function profiles(array $findings): array
    {
        $ids = $profiles = $aliases = [];
        foreach ($findings as $row) {
            $key = $row['key'] ?? null;
            $rule = $row['rule'] ?? null;
            $severity = $row['severity'] ?? null;
            $minor = $row['amount_minor'] ?? null;
            if (!is_string($key) || $key==='' || isset($aliases[$key])
                || !is_string($rule) || !ExplanationLanguage::supported($rule)
                || !in_array($severity,['high','medium','low'],true)
                || ($minor!==null && !is_int($minor))) {
                throw new InvalidArgumentException();
            }
            $zero = $rule==='momo_difference' && $minor===0;
            $group = $rule.'|'.$severity.'|'.(int)$zero;
            if (!isset($ids[$group])) {
                $id = 'p'.bin2hex(random_bytes(8));
                $ids[$group] = $id;
                $profiles[$id] = [
                    'id'=>$id, 'rule'=>$rule, 'severity'=>$severity,
                    'options'=>ExplanationLanguage::options($rule,$zero),
                ];
            }
            $aliases[$key] = $ids[$group];
        }
        return [$profiles,$aliases];
    }

    private function request(string $model, array $profiles): array
    {
        $enum = static fn(array $values): array => ['type'=>'string','enum'=>array_values(array_unique($values))];
        $fields = [
            'id'=>$enum(array_keys($profiles)),
            'basis'=>$enum(array_column($profiles,'rule')),
            'uncertainty'=>$enum(['scope','cause']),
            'check'=>$enum(['original','history']),
        ];
        $item = ['type'=>'object','properties'=>$fields,'required'=>array_keys($fields),'additionalProperties'=>false];
        $schema = [
            'type'=>'object', 'additionalProperties'=>false, 'required'=>['items'],
            'properties'=>['items'=>['type'=>'array','items'=>$item]],
        ];
        return [
            'model'=>$model, 'store'=>false, 'tools'=>[], 'max_output_tokens'=>self::OUTPUT_LIMIT,
            'instructions'=>'For every evidence profile select the most useful explanation, uncertainty and next evidence check. '
                .'Return its exact id and rule as basis for the supplied explanation. Choose the most specific supported uncertainty key. '
                .'Choose one check key: original for primary evidence or history for changed positions and linked reviews. '
                .'Respect severity and unresolved review even at zero. Include each id once. Return only the specified codes.',
            'input'=>json_encode(array_values($profiles), JSON_THROW_ON_ERROR),
            'text'=>['format'=>['type'=>'json_schema','name'=>'assurance_notes','strict'=>true,'schema'=>$schema]],
        ];
    }

    /** Validate the entire reply before selecting any wording. Partial results are never used. */
    private function validate(array $reply, array $profiles, array &$meta): array
    {
        if (($reply['model']??null)!==$meta['model']) throw new InvalidArgumentException();
        $this->recordUsage($reply['usage']??null,$meta);
        if (($reply['status']??null)!=='completed' || isset($reply['error']) || isset($reply['incomplete_details'])
            || !is_array($reply['output']??null) || !array_is_list($reply['output'])) {
            throw new InvalidArgumentException();
        }
        $text = null;
        foreach ($reply['output'] as $entry) {
            if (($entry['type']??null)==='reasoning') continue;
            if ($text!==null || ($entry['type']??null)!=='message' || ($entry['role']??null)!=='assistant'
                || ($entry['status']??null)!=='completed' || !is_array($entry['content']??null)
                || count($entry['content'])!==1 || ($entry['content'][0]['type']??null)!=='output_text'
                || !is_string($entry['content'][0]['text']??null)) {
                throw new InvalidArgumentException();
            }
            $text = $entry['content'][0]['text'];
        }
        if ($text===null || strlen($text)>65536) throw new InvalidArgumentException();
        $data = json_decode($text,true,8,JSON_THROW_ON_ERROR);
        // All legal strings are ASCII tokens without whitespace. Reject duplicate
        // JSON properties and object/list coercion before consuming the choices.
        if (json_encode($data,JSON_THROW_ON_ERROR)!==preg_replace('/[ \t\r\n]+/', '', $text)
            || !is_array($data) || array_keys($data)!==['items'] || !is_array($data['items'])
            || !array_is_list($data['items']) || count($data['items'])!==count($profiles)) {
            throw new InvalidArgumentException();
        }
        $notes = [];
        foreach ($data['items'] as $row) {
            $id = $row['id'] ?? null;
            if (!is_array($row) || count($row)!==4 || !is_string($id) || !isset($profiles[$id]) || isset($notes[$id])
                || ($row['basis']??null)!==$profiles[$id]['rule']
                || !in_array($row['uncertainty']??null,['scope','cause'],true)
                || !in_array($row['check']??null,['original','history'],true)) {
                throw new InvalidArgumentException();
            }
            $approved = $profiles[$id]['options'];
            $notes[$id] = [
                'explanation'=>$approved['explanation'],
                'uncertainty'=>$approved['uncertainty'][$row['uncertainty']],
                'check'=>$approved['check'][$row['check']],
            ];
        }
        return $notes;
    }
}
