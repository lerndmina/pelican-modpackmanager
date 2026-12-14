<?php

use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Cosmii02\ModpackManager\Services\ModpackInstallService;

function installService(?RetryingDaemonFileRepository $repo = null): ModpackInstallService
{
    $repo ??= Mockery::mock(RetryingDaemonFileRepository::class)->shouldIgnoreMissing();

    return new ModpackInstallService($repo);
}

function callPrivate(object $object, string $method, array $args)
{
    $ref = new ReflectionMethod($object, $method);

    return $ref->invokeArgs($object, $args);
}

/** Read a private property (for asserting service state). */
function readPrivate(object $object, string $property)
{
    return (new ReflectionProperty($object, $property))->getValue($object);
}
