<?php

declare(strict_types=1);

/**
 * @return Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithUnion
 */
return static function (mixed $stream, \Psr\Container\ContainerInterface $transformers, \Symfony\Component\JsonStreamer\Read\LazyInstantiator $instantiator, array $options): mixed {
    $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'] = static function ($stream, $offset, $length, $nested, $decoded) use ($options, $transformers, $instantiator, &$providers) {
        $data = \Symfony\Component\JsonStreamer\Read\Splitter::splitDict($stream, $offset, $length, $nested);
        if (null === $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'));
        }
        return $instantiator->instantiate(\Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithUnion::class, static function ($object) use ($stream, $data, $decoded, $options, $transformers, $instantiator, &$providers) {
            $properties = [];
            foreach ($data as $k => $v) {
                match ($k) {
                    'value' => $properties['value'] = $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null']($stream, $v[0], $v[1], $v[2], $decoded),
                    default => \Symfony\Component\JsonStreamer\Read\Decoder::validateStream($stream, $v[0], $v[1]),
                };
            }
            foreach ($properties as $name => $value) {
                try {
                    $object->{$name} = $value;
                } catch (\TypeError $e) {
                    throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException($e->getMessage(), 0, $e);
                }
            }
        });
    };
    $providers['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>'] = static function ($stream, $offset, $length, $nested, $decoded) use ($options, $transformers, $instantiator, &$providers, &$readers) {
        $data = \Symfony\Component\JsonStreamer\Read\Splitter::splitList($stream, $offset, $length, $nested);
        if (null === $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>'));
        }
        $collection = [];
        foreach ($data as $k => $v) {
            $collection[$k] = $readers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $v[0], $v[1], $v[2], $decoded);
        }
        return $collection;
    };
    $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'] = static function ($data) use ($options, $transformers, &$denormalizers) {
        if (!$data instanceof \stdClass && [] !== $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'));
        }
        $data = (array) $data;
        $object = (new \ReflectionClass(\Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithUnion::class))->newInstanceWithoutConstructor();
        if (\array_key_exists('value', $data)) {
            $value = $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null']($data['value']);
            try {
                $object->{'value'} = $value;
            } catch (\TypeError $e) {
                throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException($e->getMessage(), 0, $e);
            }
        }
        return $object;
    };
    $denormalizers['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>'] = static function ($data) use ($options, $transformers, &$denormalizers) {
        if (!(\is_array($data))) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>'));
        }
        $collection = [];
        foreach ($data as $k => $v) {
            $collection[$k] = $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($v);
        }
        return $collection;
    };
    $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'] = static function ($data) use ($options, $transformers, &$denormalizers) {
        if (\is_array($data)) {
            return $denormalizers['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>']($data);
        }
        if ($data instanceof \stdClass) {
            return $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($data);
        }
        if (null === $data) {
            return null;
        }
        if ([] === $data) {
            return $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($data);
        }
        throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'));
    };
    $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'] = static function ($stream, $offset, $length, $data, $nested) use (&$validators) {
        if ($data instanceof \stdClass) {
            foreach (\Symfony\Component\JsonStreamer\Read\Splitter::splitDict($stream, $offset, $length, $nested) ?? [] as $k => $v) {
                match ($k) {
                    'value' => $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null']($stream, $v[0], $v[1], $data->{$k} ?? null, $v[2]),
                    default => null,
                };
            }
        }
    };
    $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'] = static function ($stream, $offset, $length, $data, $nested) use (&$validators) {
        if (\is_array($data)) {
            $validators['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>']($stream, $offset, $length, $data, $nested);
            return;
        }
        if ($data instanceof \stdClass) {
            $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $offset, $length, $data, $nested);
            return;
        }
    };
    $validators['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>'] = static function ($stream, $offset, $length, $data, $nested) use (&$validators) {
        if (\is_array($data)) {
            foreach (\Symfony\Component\JsonStreamer\Read\Splitter::splitList($stream, $offset, $length, $nested) ?? [] as $k => $v) {
                $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $v[0], $v[1], \is_array($data) ? ($data[$k] ?? null) : ($data->{$k} ?? null), $v[2]);
            }
        }
    };
    $readers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion'] = static function ($stream, $offset, $length, $nested, $decoded) use (&$providers, &$denormalizers, &$validators) {
        $contents = \Symfony\Component\JsonStreamer\Read\Decoder::readStream($stream, $offset, $length);
        try {
            $data = \Symfony\Component\JsonStreamer\Read\Decoder::decodeContents($contents, false);
        } catch (\Symfony\Component\JsonStreamer\Exception\InvalidStreamException $e) {
            if (\JSON_ERROR_INVALID_PROPERTY_NAME !== $e->getPrevious()?->getCode()) {
                throw $e;
            }
            return $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $offset, $length, $nested, $decoded);
        }
        if (\Symfony\Component\JsonStreamer\Read\Decoder::hasDuplicateKeys($contents, $data)) {
            $validators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $offset, $length, $data, []);
        }
        return $denormalizers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($data);
    };
    $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'] = static function ($stream, $offset, $length, $nested, $decoded) use ($options, $transformers, $instantiator, &$providers) {
        if ($nested && $decoded) {
            $data = '[' === stream_get_contents($stream, 1, $offset) || \Symfony\Component\JsonStreamer\Read\Splitter::hasListKeys($stream, $offset, $length, $nested) ? [] : [1 => 1];
            if (\is_array($data) && \array_is_list($data)) {
                return $providers['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>']($stream, $offset, $length, $nested, true);
            }
            if (\is_array($data)) {
                return $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $offset, $length, $nested, true);
            }
            if (null === $data) {
                return null;
            }
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'));
        }
        $data = \Symfony\Component\JsonStreamer\Read\Decoder::decodeStream($stream, $offset, $length);
        if (\is_array($data) && \array_is_list($data)) {
            return $providers['list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>']($stream, $offset, $length, $nested, true);
        }
        if (\is_array($data)) {
            return $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, $offset, $length, $nested, true);
        }
        if (null === $data) {
            return null;
        }
        throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion|list<Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion>|null'));
    };
    return $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\SelfReferencingDummyWithUnion']($stream, 0, null, [], false);
};
