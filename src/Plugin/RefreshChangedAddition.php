<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Plugin;

use Hyva\Checkout\Magewire\Checkout\AddressView\AbstractMagewireAddressForm;
use Magewirephp\Magewire\Component;
use Magewirephp\Magewire\Model\Hydrator\Property;
use Magewirephp\Magewire\Model\ResponseInterface;

/**
 * Magewire refreshes a focused input only when the response marks its property dirty, and it marks only the
 * properties the request sent. The postcode check changes the house number addition in a request that sent the
 * postcode or house number, typically after the customer tabbed from the house number into the addition, which
 * then kept showing the old addition. Mark the addition dirty whenever the request changed it.
 */
class RefreshChangedAddition
{
    private const string ADDITION_PROPERTY = 'address.street.2';

    public function afterDehydrate(
        Property $subject,
        mixed $result,
        Component $component,
        ResponseInterface $response
    ): mixed {
        if (!$component instanceof AbstractMagewireAddressForm || !$response->getRequest()->isSubsequent()) {
            return $result;
        }

        $before = (string) ($response->getRequest()->getServerMemo('data')['address']['street'][2] ?? '');
        $after = (string) ($response->getServerMemo('data')['address']['street'][2] ?? '');
        $dirty = $response->effects['dirty'] ?? [];

        if ($before !== $after && !in_array(self::ADDITION_PROPERTY, $dirty, true)) {
            $response->effects['dirty'][] = self::ADDITION_PROPERTY;
        }

        return $result;
    }
}
