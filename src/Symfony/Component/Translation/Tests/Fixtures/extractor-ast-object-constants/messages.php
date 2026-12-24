<?php

class Notifier
{
    public function notify($translator, $status)
    {
        $translator->trans($this::SUBJECT);
        $translator->trans('message using a constant as domain', [], $status::DOMAIN);
        $translator->trans('message after the constants');
    }
}
