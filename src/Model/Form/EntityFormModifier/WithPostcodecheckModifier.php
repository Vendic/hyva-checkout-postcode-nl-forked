<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Model\Form\EntityFormModifier;

use Hyva\Checkout\Magewire\Checkout\AddressView\AbstractMagewireAddressForm;
use Hyva\Checkout\Magewire\Checkout\AddressView\MagewireAddressFormInterface;
use Hyva\Checkout\Model\Form\EntityFieldInterface;
use Hyva\Checkout\Model\Form\EntityFormInterface;
use Hyva\Checkout\Model\Form\EntityFormModifierInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Trinos\PostcodeNL\Model\Config;
use Trinos\PostcodeNL\Model\PostcodeManagement;

class WithPostcodecheckModifier implements EntityFormModifierInterface
{
    public const string KEY_MANUAL_MODE = 'postcodenl_manual_mode';

    /**
     * Field data key holding the house number additions Postcode.nl knows for the address,
     * rendered as suggestions for the addition input.
     */
    public const string KEY_ADDITION_SUGGESTIONS = 'postcodenl_addition_suggestions';

    /**
     * Object ids of the fields the customer changed in the current request, by form object id.
     *
     * @var array<int, array<int, true>>
     */
    private array $changedFields = [];

    public function __construct(
        private readonly PostcodeManagement $postcodeManagement,
        private readonly Config $config,
    ) {
    }

    public function apply(EntityFormInterface $form): EntityFormInterface
    {
        $form->registerModificationListener(
            'explodeStreetRows',
            'form:build',
            [$this, 'explodeStreetRows']
        );

        $form->registerModificationListener(
            'initPostcodeCheckFields',
            'form:build',
            [$this, 'initPostcodeCheckFields']
        );

        $form->registerModificationListener(
            'manualModeUpdated',
            'form:build:magewire',
            [$this, 'validatePostcode']
        );

        $form->registerModificationListener(
            'postcodenlFieldUpdated',
            'form:field:updated',
            [$this, 'trackChangedField']
        );

        $form->registerModificationListener(
            'postcodenlShippingUpdated',
            'form:updated',
            [$this, 'postcodeCheck']
        );

        $form->registerModificationListener(
            'removeAutoSave',
            'form:build:magewire',
            [$this, 'removeAutoSave']
        );

        return $form;
    }

    public function initPostcodeCheckFields(EntityFormInterface $form): void
    {
        $country = $form->getField(AddressInterface::KEY_COUNTRY_ID)->getValue();
        $manualMode = $form->getField(self::KEY_MANUAL_MODE);
        $street = $form->getField(AddressInterface::KEY_STREET);
        $houseNumber = $street->getRelatives()[1] ?? null;
        $addition = $street->getRelatives()[2] ?? null;
        $city = $form->getField(AddressInterface::KEY_CITY);

        $houseNumber?->setAttribute('autocomplete', 'address-line2');
        $addition?->setAttribute('autocomplete', 'address-line3');

        if ($country !== 'NL' || !$this->config->isEnabled()) {
            if ($manualMode) {
                $form->removeField($manualMode);
            }
            $street->enable();
            $city->enable();
        } else {
            $this->onManualModeUpdated($form);
        }
    }

    public function validatePostcode(EntityFormInterface $form): ?array
    {
        if (!$this->config->isEnabled()
            || $form->getField(AddressInterface::KEY_COUNTRY_ID)?->getValue() !== 'NL'
        ) {
            return null;
        }
        $manualMode = $form->getField(self::KEY_MANUAL_MODE);
        if (!$manualMode || $manualMode->getValue()) {
            return null;
        }
        $postcode = $form->getField(AddressInterface::KEY_POSTCODE);
        $street = $form->getField(AddressInterface::KEY_STREET);
        $housenumber = $street->getRelatives()[1] ?? null;
        $addition = $street->getRelatives()[2] ?? null;

        if (!$postcode?->getValue() || !$housenumber?->getData('value')) {
            return null;
        }

        $response = json_decode($this->postcodeManagement->getPostcodeInformation(
            $postcode->getValue() ?? '',
            $housenumber?->getValue() ?? '',
            $addition?->getValue() ?? '',
        ), true);

        if (isset($response['exception'])) {
            $manualMode->setAttribute('data-msg-magewire', $response['exception']);
            $manualMode->setAttribute('data-magewire-is-valid', '0');
            return $response;
        }

        // Suggest the known additions instead of setting them as options: options turn the field into a
        // select, which the street renderer outputs as <input type="select">, and a select would not allow
        // an addition that Postcode.nl does not know.
        $suggestions = array_values(array_filter(
            array_map('strval', $response['houseNumberAdditions'] ?? []),
            static fn (string $knownAddition): bool => $knownAddition !== ''
        ));
        if ($suggestions) {
            $addition?->setData(self::KEY_ADDITION_SUGGESTIONS, $suggestions);
        }

        return $response;
    }

    public function onManualModeUpdated(EntityFormInterface $form): void
    {
        $manualMode = $form->getField(self::KEY_MANUAL_MODE);
        $postcode = $form->getField(AddressInterface::KEY_POSTCODE);
        $street = $form->getField(AddressInterface::KEY_STREET);
        $housenumber = $street->getRelatives()[1] ?? null;
        $addition = $street->getRelatives()[2] ?? null;
        $city = $form->getField(AddressInterface::KEY_CITY);

        if ($manualMode && $manualMode->getValue()) {
            $street->enable();
            $city->enable();
            $addition?->unsetData(self::KEY_ADDITION_SUGGESTIONS);
        } else {
            $street->disable();
            $city->disable();
        }

        foreach ([$postcode, $housenumber, $addition, $manualMode] as $field) {
            if ($field) {
                $field->setAttribute('@change.capture', '$wire.store');
            }
        }
    }

    public function removeAutoSave(EntityFormInterface $form): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $manualMode = $form->getField(self::KEY_MANUAL_MODE);
        $postcode = $form->getField(AddressInterface::KEY_POSTCODE);
        $street = $form->getField(AddressInterface::KEY_STREET);
        $housenumber = $street->getRelatives()[1] ?? null;
        $addition = $street->getRelatives()[2] ?? null;

        foreach ([$postcode, $housenumber, $addition, $manualMode] as $field) {
            if ($field) {
                $field->removeAttribute('data-autosave');
            }
        }
    }

    /**
     * Hyvä dispatches form:field:updated for every field the customer changed, before form:updated.
     */
    public function trackChangedField(EntityFormInterface $form, EntityFieldInterface $field): void
    {
        $this->changedFields[spl_object_id($form)][spl_object_id($field)] = true;
    }

    public function postcodeCheck(EntityFormInterface $form, MagewireAddressFormInterface $formComponent): void
    {
        $changedFields = $this->changedFields[spl_object_id($form)] ?? [];
        unset($this->changedFields[spl_object_id($form)]);

        $country = $form->getField(AddressInterface::KEY_COUNTRY_ID)->getValue();
        if ($country != 'NL' || !$this->config->isEnabled()) {
            return;
        }

        $manualMode = $form->getField(self::KEY_MANUAL_MODE);
        if ($manualMode && $manualMode->getValue()) {
            return;
        }

        $response = $this->validatePostcode($form);

        $postcode = $form->getField(AddressInterface::KEY_POSTCODE);
        $street = $form->getField(AddressInterface::KEY_STREET);
        $city = $form->getField(AddressInterface::KEY_CITY);
        $housenumber = $street->getRelatives()[1] ?? null;
        $addition = $street->getRelatives()[2] ?? null;

        if (!$response || isset($response['exception'])) {
            $street->setValue('');
            $city->setValue('');
            return;
        }

        $postcode->setValue($response['postcode']);
        $street->setValue($response['street']);
        $city->setValue($response['city']);
        $housenumber?->setValue($response['houseNumber']);

        if ($addition) {
            // An addition the customer typed for this address is kept. One left over from the previous
            // address, after a change of postcode or house number only, is kept only when it exists there.
            $isChanged = static fn (?EntityFieldInterface $field): bool
                => $field && isset($changedFields[spl_object_id($field)]);
            $isLeftOver = !$isChanged($addition) && ($isChanged($postcode) || $isChanged($housenumber));

            $addition->setValue($this->resolveAddition((string) $addition->getValue(), $response, !$isLeftOver));
        }
    }

    /**
     * Postcode.nl returns houseNumberAddition null when it does not know the given addition, for example
     * "A12" where it knows "A 12", or any addition for an address without known additions. Use the spelling
     * Postcode.nl knows when the addition only differs in case, spaces or dashes; otherwise keep it as typed
     * when $keepUnknown, or clear it.
     */
    private function resolveAddition(string $typedAddition, array $response, bool $keepUnknown): string
    {
        if (isset($response['houseNumberAddition'])) {
            return (string) $response['houseNumberAddition'];
        }

        $typedAddition = trim($typedAddition);
        $typedKey = $this->normalizeAddition($typedAddition);
        if ($typedKey === '') {
            return $typedAddition;
        }

        foreach ($response['houseNumberAdditions'] ?? [] as $knownAddition) {
            if ($this->normalizeAddition((string) $knownAddition) === $typedKey) {
                return (string) $knownAddition;
            }
        }

        return $keepUnknown ? $typedAddition : '';
    }

    private function normalizeAddition(string $addition): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $addition));
    }

    public function explodeStreetRows(EntityFormInterface $form): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $streetField = $form->getField(AddressInterface::KEY_STREET);
        foreach ($streetField->getRelatives() as $relative) {
            // Change id so the field can coexist with the original street field
            $relative->setData('id', "{$streetField->getName()}.{$relative->getPosition()}");
            $form->addField($relative);
        }
    }
}
