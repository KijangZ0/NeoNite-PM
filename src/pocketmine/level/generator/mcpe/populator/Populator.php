<?php

/*
 * Populator - the per-biome decorate() overrides of the MCPE 0.14.3
 * Biome system, one subclass per vanilla Biome::decorate override.
 *
 * PMMP models its whole decoration system as generator/populator/
 * (chunk-level passes) + generator/object/ (block structures); this
 * is the mcpe-exact counterpart: the object/ classes are the vanilla
 * Features, the populator/ classes are the per-biome decorate()
 * overrides that tweak the decorator profile and place the
 * biome-specific extras BEFORE the common BiomeDecorator::decorate
 * loop (and its post-loop tail).
 *
 * The streams stay vanilla: every populator only calls the
 * BiomeDecorator's helpers, in the exact decompiled order.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\mcpe\BiomeDecorator;

abstract class Populator{

        /**
         * The biome decorate() override.
         *
         * @param BiomeDecorator $d        the driving decorator
         * @param array          $profile  the biome's decorator fields (modified in place)
         *
         * @return void
         */
        abstract public function decorate(BiomeDecorator $d, array &$profile);
}
