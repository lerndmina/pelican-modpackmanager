<?php

namespace Cosmii02\ModpackManager\Support;

use RuntimeException;

/** Rolls back an install attempt that InstallGate refused. */
final class InstallRefusedException extends RuntimeException
{
}
