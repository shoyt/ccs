<?php

declare(strict_types=1);

namespace CCS\Configuration;

use CCS\Api\Input;
use CCS\Api\Problem;
use stdClass;

final class ClientEdit
{
    public static function update(mixed $template, ?stdClass $graph, string $client, mixed $desired): mixed
    {
        $key = DocumentJson::propertyName($client);
        if (!$template instanceof stdClass || !($template->clientIds ?? null) instanceof stdClass) {
            throw new Problem(403,'FORBIDDEN','Client is unavailable.');
        }
        $registry = $template->clientIds;
        $overlay = $registry->{$key} ?? null;
        if (!$overlay instanceof stdClass) {throw new Problem(403,'FORBIDDEN','Client is unavailable.');}
        if ($desired !== null && !$desired instanceof stdClass) {
            throw new Problem(400,'INVALID_OVERLAY','Supply the edited resolved object or null to clear overrides.');
        }
        $visible = Template::view($template,'resolved',$client,$graph);
        $updated = $desired === null || (array)$desired === [] ? new stdClass()
            : self::changes($overlay,$visible instanceof stdClass ? $visible : new stdClass(),$desired);
        foreach (['clientIds','$exclude','$callbackUri'] as $reserved) {
            unset($updated->{$reserved});
            if (property_exists($overlay,$reserved)) {
                $updated->{$reserved} = $overlay->{$reserved};
            }
        }
        $registry = clone $registry;
        $registry->{$key} = $updated;
        $template = clone $template;
        $template->clientIds = $registry;
        return $template;
    }

    private static function changes(stdClass $local,stdClass $visible,stdClass $desired): stdClass
    {
        $result = clone $local;
        foreach (get_object_vars($visible) as $key=>$_) {
            if (!property_exists($desired,(string)$key)) {unset($result->{$key});}
        }
        foreach (get_object_vars($desired) as $key=>$value) {
            $prior = $visible->{$key} ?? null;
            if (property_exists($visible,(string)$key) &&
                DocumentJson::encode(Input::canonical($prior)) === DocumentJson::encode(Input::canonical($value))) {
                continue;
            }
            $own = $local->{$key} ?? null;
            $result->{$key} = $prior instanceof stdClass && $value instanceof stdClass
                ? self::changes($own instanceof stdClass ? $own : new stdClass(),$prior,$value) : $value;
        }
        return $result;
    }
}
