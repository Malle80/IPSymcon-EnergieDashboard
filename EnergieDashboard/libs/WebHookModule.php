<?php

declare(strict_types=1);

// Constants are defined by IP-Symcon 5.0 and newer.
if (!defined('IPS_KERNELMESSAGE')) {
    define('IPS_KERNELMESSAGE', 10100);
}
if (!defined('KR_READY')) {
    define('KR_READY', 10103);
}

/**
 * Legacy WebHook base class for modules extending IPSModule.
 * Based on the official Symcon WebHookModule implementation.
 */
class WebHookModule extends IPSModule
{
    private string $hook = '';

    public function __construct($InstanceID)
    {
        parent::__construct($InstanceID);
        $this->hook = 'edash-live-' . $InstanceID;
    }

    public function Create()
    {
        parent::Create();
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        if ($Message == IPS_KERNELMESSAGE && isset($Data[0]) && $Data[0] == KR_READY) {
            $this->RegisterLegacyHook('/hook/' . $this->hook);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RegisterLegacyHook('/hook/' . $this->hook);
        }
    }

    private function RegisterLegacyHook(string $WebHook): void
    {
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) === 0) {
            return;
        }

        $webHookID = $ids[0];
        $hooks = json_decode(IPS_GetProperty($webHookID, 'Hooks'), true);
        if (!is_array($hooks)) {
            $hooks = [];
        }

        $found = false;
        foreach ($hooks as $index => $hook) {
            if (($hook['Hook'] ?? '') !== $WebHook) {
                continue;
            }
            if ((int)($hook['TargetID'] ?? 0) === $this->InstanceID) {
                return;
            }
            $hooks[$index]['TargetID'] = $this->InstanceID;
            $found = true;
        }

        if (!$found) {
            $hooks[] = ['Hook' => $WebHook, 'TargetID' => $this->InstanceID];
        }

        IPS_SetProperty($webHookID, 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($webHookID);
    }

    protected function ProcessHookData()
    {
        $this->SendDebug('WebHook', 'Array POST: ' . print_r($_POST, true), 0);
    }
}
