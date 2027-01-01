<?php

namespace App\Helpers;

use Carbon\Carbon;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Support\Carbon as IlluminateCarbon;

class BladeHelper
{
    public function createTimeTag($date, array $props = [])
    {
        // guard against null or empty strings (which are obviously invalid input)
        if (empty($date)) {
            return '';
        }

        if (is_string($date)) {
            $date = new Carbon($date);
        } elseif (! ($date instanceof Carbon) && ! ($date instanceof IlluminateCarbon)) {
            throw new \Exception('Unsupported data type: '.get_class($date));
        }

        $html[] = '<time datetime="'.htmlentities($date->toIso8601String(), ENT_QUOTES).'"';
        foreach ($props as $attribute => $value) {
            $html[] = ' '.htmlentities($attribute, ENT_QUOTES).'="'.htmlentities($value, ENT_QUOTES).'"';
        }
        $html[] = '>';
        $html[] = htmlentities($date->diffForHumans(), ENT_QUOTES);
        $html[] = '</time>';

        return implode('', $html);
    }

    /**
     * JSON for the inside of a <script>, where entities aren't decoded. Use jsonSerialize() for attributes.
     */
    public function jsonSerializeForScript($data): string
    {
        return json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function jsonSerialize($data, $pretty = false)
    {
        $options = $pretty ? JSON_PRETTY_PRINT : 0;
        $json = '';
        if ($data instanceof Jsonable) {
            $json = $data->toJSON($options);
        } else {
            $tmp = json_encode($data, $options);
            if ($tmp !== false) {
                $json = $tmp;
            }
        }

        return htmlentities($json, ENT_QUOTES);
    }
}
