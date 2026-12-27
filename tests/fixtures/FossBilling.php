<?php

declare(strict_types=1);

namespace FOSSBilling {
    if (!class_exists(Exception::class)) {
        class Exception extends \Exception
        {
        }
    }

    if (!interface_exists(InjectionAwareInterface::class)) {
        interface InjectionAwareInterface
        {
            public function setDi(\Pimple\Container $di): void;

            public function getDi(): ?\Pimple\Container;
        }
    }
}

namespace FOSSBilling\Interfaces {
    if (!interface_exists(WidgetProviderInterface::class)) {
        interface WidgetProviderInterface
        {
            public function getWidgets(): array;
        }
    }
}

namespace Pimple {
    if (!class_exists(Container::class)) {
        class Container implements \ArrayAccess
        {
            public array $values = [];

            public function offsetExists(mixed $offset): bool
            {
                return array_key_exists($offset, $this->values);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->values[$offset];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->values[$offset] = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->values[$offset]);
            }
        }
    }
}
