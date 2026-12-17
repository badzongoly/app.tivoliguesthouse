<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use UnexpectedValueException;

/** One complete UTC day of simulated inbound wallet activity. No provider format is enabled. */
final class MerchantStatement
{
    public const MAX_BYTES = 65536;

    public static function checkDay(string $day): void
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$day,$m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new UnexpectedValueException('Invalid merchant day.');
        }
    }

    public static function parse(string $bytes): array
    {
        if (PHP_INT_SIZE < 8 || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new UnexpectedValueException('Invalid synthetic statement size or platform.');
        }
        $text = str_replace("\r\n","\n",$bytes);
        $lines = explode("\n",str_ends_with($text,"\n") ? substr($text,0,-1) : $text);
        $fields = explode('|',array_shift($lines));
        if (count($fields)!==10 || array_slice($fields,0,3)!==['TIVOLI-SYNTH-1','SYNTH-MOMO','GHS']
            || $fields[4]!=='COMPLETE' || $fields[5] !== (string)count($lines) || count($lines)>256) {
            throw new UnexpectedValueException('Invalid synthetic statement header or row count.');
        }
        $day = $fields[3];
        self::checkDay($day);
        $digest = hash('sha256',$bytes);
        $rows = [];
        $gross = $fees = $reversed = 0;
        foreach ($lines as $offset=>$line) {
            $columns = explode('|',$line);
            if (count($columns)!==6) throw new UnexpectedValueException('Invalid statement row shape.');
            [$id,$at,$kind,$reference,$amount,$fee] = $columns;
            if (!preg_match('/^SYN-[A-Z0-9-]{1,60}$/D',$id) || isset($rows[$id])
                || !preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ$/D',$at)
                || substr($at,0,10)!==$day
                || !in_array($kind,['CREDIT','REVERSAL'],true)
                || !preg_match('/^(?:[A-Za-z0-9][A-Za-z0-9._-]{0,119})?$/D',$reference)
                || !preg_match('/^[1-9]\d{0,11}$/D',$amount)
                || !preg_match('/^(?:0|[1-9]\d{0,11})$/D',$fee)
                || (int)$fee >= (int)$amount || ($kind==='REVERSAL' && $fee!=='0')) {
                throw new UnexpectedValueException('Invalid or repeated merchant transaction.');
            }
            $rows[$id] = ['evidence'=>$digest.':'.($offset+1),'day'=>$day,'reference'=>$reference,
                'kind'=>$kind,'amount'=>(int)$amount,'fee'=>(int)$fee];
            if ($kind==='CREDIT') $gross += (int)$amount;
            else $reversed += (int)$amount;
            $fees += (int)$fee;
        }
        $declared = array_slice($fields,6);
        if ($declared !== array_map('strval',[$gross,$fees,$reversed,$gross-$fees-$reversed])) {
            throw new UnexpectedValueException('Statement control totals differ.');
        }
        return compact('day','digest','rows');
    }

    /** Recheck the retained originals before using them. RAW statements stay inside the encrypted journal. */
    public static function history(array $events): array
    {
        $byDay = $ids = [];
        foreach ($events as $event) {
            $statement = self::parse($event['data']['statement'] ?? '');
            if (isset($byDay[$statement['day']]) || array_intersect_key($ids,$statement['rows'])) {
                throw new UnexpectedValueException('Conflicting merchant history requires review.');
            }
            $ids += array_fill_keys(array_keys($statement['rows']),true);
            $byDay[$statement['day']] = ['id'=>(int)$event['id']] + $statement;
        }
        return $byDay;
    }

    /** Must be called under the shared lock. One evidence event per account and day. */
    public static function replay(array $byDay, array $new): ?int
    {
        $existing = $byDay[$new['day']] ?? null;
        if ($existing) {
            if (hash_equals($existing['digest'],$new['digest'])) return $existing['id'];
            throw new UnexpectedValueException('Different evidence already exists for this day.');
        }
        foreach ($byDay as $prior) {
            if (array_intersect_key($prior['rows'],$new['rows'])) {
                throw new UnexpectedValueException('Transaction identity already retained for another day.');
            }
        }
        return null;
    }
}
