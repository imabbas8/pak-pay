<?php

declare(strict_types=1);

namespace PakPay\PakPay\Exceptions;

/**
 * Thrown when a flow is requested from a gateway that does not support it.
 *
 * The package never fakes an unsupported flow. For example calling charge()
 * (direct wallet) on a hosted-redirect-only gateway raises this exception.
 *
 * gateway() is the gateway key, errorCode() is the stable code
 * "unsupported_flow", and flow() is the flow that was requested.
 */
class UnsupportedFlowException extends PakPayException
{
    public function __construct(
        string $message = '',
        ?string $gatewayName = null,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?\Throwable $previous = null,
        private ?string $flow = null,
    ) {
        parent::__construct(
            $message,
            $gatewayName,
            $errorCode ?? 'unsupported_flow',
            $httpStatus,
            $previous
        );
    }

    /** The flow that is not supported (e.g. "charge"), when known. */
    public function flow(): ?string
    {
        return $this->flow;
    }

    /**
     * @param string $gateway The gateway key (e.g. "easypaisa").
     * @param string $flow    The flow that is not supported (e.g. "charge").
     */
    public static function make(string $gateway, string $flow): self
    {
        return new self(
            "Gateway [{$gateway}] does not support the [{$flow}] flow.",
            gatewayName: $gateway,
            errorCode: 'unsupported_flow',
            flow: $flow,
        );
    }
}
