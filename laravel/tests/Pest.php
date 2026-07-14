<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Feature: app Laravel completo contra Postgres real (RefreshDatabase).
uses(TestCase::class, RefreshDatabase::class)->in('Feature');

// Unit: sem banco.
uses(TestCase::class)->in('Unit');
