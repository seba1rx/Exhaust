<?php

namespace Exhaust\Tools;

class CastingTool
{
    /**
     * Casts an array to an object
     *
     * @param array $input
     * @param object
     */
    public static function arrayToObject(array $input): object
    {
        // json_encode([]) is "[]", which decodes back to an array and breaks the object return type
        if (empty($input)) {
            return new \stdClass();
        }
        return json_decode(json_encode($input));
    }

    /**
     * Casts an object into an array
     *
     * @param array $input
     * @param object
     */
    public static function objectToArray(array|\stdClass $input): array
    {
        return json_decode(json_encode($input), true);
    }

    /**
     * If type of $input is not array then try to cast it to array or wrap it into an assoc array
     *
     * @param mixed $input
     * @param object
     */
    public static function preferAssocArray(mixed $input): array
    {
        if(is_array($input)){
            if(array_is_list($input)){
                /**
                 * if it is an array list, example: ['red', 'blue', green]
                 * then conver to ['red' => 'red', 'blue' => 'blue', 'green' => 'green']
                 */
                $assoc = [];
                foreach($input as $item){
                    $assoc["{$item}"] = $item;
                }
                return $assoc;
            }else{
                ## if it is an assoc array return without changes
                return $input;
            }
        }
        if(is_object($input)){
            ## if it is an object, convert to array
            return json_decode(json_encode($input), true);
        }else{
            /**
             * if it is a var, wrap in an assoc array
             * convert 'foo' into ['foo' => 'foo']
             * convert 123 into ['123' => 123]
             */
            $asString = (string)$input;
            return [$asString => $input];
        }
    }

    /**
     * Casts the value to the identified type (int, float, bool, string, null).
     *
     * The rules of the request payload (Request uses this method):
     * + '42', '-5', '0' → int (up to 18 digits; longer ids stay strings, no precision is lost)
     * + '3.14', '-1.5' → float
     * + 'TRUE' / 'false' (any case) → bool
     * + numeric strings with leading zeros ('007'), exponents ('1e3') and anything else stay strings
     * + null, bool, int, float and objects are returned as they are
     * + arrays are walked recursively, so nested structures keep their shape
     *
     * @param mixed $value
     * @return mixed the cast scalar, the recursively cast array, or the original object/null
     */
    public static function castToDetectedType(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::castToDetectedType($item), $value);
        }

        if (is_object($value) || is_null($value) || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        $value = (string) $value;

        if (preg_match('/^-?(0|[1-9]\d{0,17})$/', $value)) {
            return (int) $value;
        }
        if (preg_match('/^-?(0|[1-9]\d*)\.\d+$/', $value)) {
            return (float) $value;
        }

        $upper = strtoupper($value);
        if ($upper === 'TRUE') {
            return true;
        }
        if ($upper === 'FALSE') {
            return false;
        }

        return $value;
    }
}
