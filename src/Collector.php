<?php

declare(strict_types=1);

namespace Botect;

final readonly class Collector
{
    public const ASSET = '/_botect/sdk.js';

    public function __construct(private Configuration $configuration) {}

    public function render(?Page $page = null, ?string $cspNonce = null): string
    {
        return $this->tag($page, $cspNonce, false);
    }

    public function template(?string $cspNonce = null): string
    {
        return '<template id="botect-collector">'.$this->tag(null, $cspNonce, true).'</template>';
    }

    /** @param array{session_token:string,ticket:string} $bootstrap */
    public function renderCheck(array $bootstrap, ?Page $page = null, ?string $cspNonce = null): string
    {
        // Never serialize the signed cookie returned by AdmissionTicket::bootstrap().
        $json = json_encode(['session_token' => $bootstrap['session_token'], 'ticket' => $bootstrap['ticket']], JSON_THROW_ON_ERROR);

        return $this->tag($page, $cspNonce, true, $json);
    }

    private function tag(?Page $page, ?string $cspNonce, bool $firstParty, ?string $bootstrap = null): string
    {
        $endpoint = rtrim($this->configuration->apiUrl, '/').'/events';
        if ($this->configuration->serverIngestEnabled && $page !== null) {
            $endpoint = $this->configuration->ingestPath.'?page_token='.rawurlencode($page->token);
        }
        $attributes = ['src' => $this->configuration->collectorUrl, 'data-site-key' => $this->configuration->siteKey, 'data-endpoint' => $endpoint];
        if ($firstParty) {
            $attributes['src'] = $this->configuration->collectorPath;
            $attributes['data-probe-endpoint'] = $this->configuration->probePath;
        }
        if ($bootstrap !== null) {
            $attributes['src'] .= '?checks=1.9.0';
            $attributes['data-bootstrap'] = $bootstrap;
            $attributes['data-check-bootstrap'] = $this->configuration->checkBootstrapPath;
        }
        if ($cspNonce !== null) {
            $attributes['nonce'] = $cspNonce;
        }
        $html = '<script async data-botect-sdk';
        foreach ($attributes as $name => $value) {
            $html .= ' '.$name.'="'.htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
        }

        return $html.'></script>';
    }
}
