<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ | |  | | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|_| |_|_|_| |_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Complete MCPE 0.14.3 biome registry, reconstructed from
 * libminecraftpe.so Biome::initBiomes() (addr 0x005bddd0) and the
 * individual Biome subclasses (DesertBiome.cpp, MesaBiome.cpp, ...).
 *
 * Everything the Ghidra decompilation could still read was taken from
 * there: biome ids, registry order, names, grass colours, leaf colours,
 * "odd" colours, height profiles, snow/rain flags and biome types.
 * Floats that Ghidra lost (temperatures, downfalls and the BiomeHeight
 * numbers) were restored from the desktop edition the engine matches
 * (the 0.14.3 registry is byte-for-byte the desktop 1.8 registry, and the
 * mutated-copy ids are baseId + 128 exactly like RegionHillsLayer uses).
 *
 * Reconstructed values are marked in comments.
 *
*/

namespace pocketmine\level\generator\biome;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\populator\Populator;
use pocketmine\utils\Random;

class Biome{

        /* ---------------------- 0.14.3 biome ids ---------------------- */
        const OCEAN = 0;
        const PLAINS = 1;
        const DESERT = 2;
        const MOUNTAINS = 3;               // "Extreme Hills"
        const FOREST = 4;
        const TAIGA = 5;
        const SWAMP = 6;                   // "Swampland"
        const RIVER = 7;
        const HELL = 8;                    // "Hell"
        const SKY = 9;                      // "The End"
        const FROZEN_OCEAN = 10;
        const FROZEN_RIVER = 11;
        const ICE_PLAINS = 12;
        const ICE_MOUNTAINS = 13;
        const MUSHROOM_ISLAND = 14;
        const MUSHROOM_ISLAND_SHORE = 15;
        const BEACH = 16;
        const DESERT_HILLS = 17;
        const FOREST_HILLS = 18;
        const TAIGA_HILLS = 19;
        const SMALL_MOUNTAINS = 20;        // "Extreme Hills Edge"
        const JUNGLE = 21;
        const JUNGLE_HILLS = 22;
        const JUNGLE_EDGE = 23;
        const DEEP_OCEAN = 24;
        const STONE_BEACH = 25;
        const COLD_BEACH = 26;
        const BIRCH_FOREST = 27;
        const BIRCH_FOREST_HILLS = 28;
        const ROOFED_FOREST = 29;
        const COLD_TAIGA = 30;
        const COLD_TAIGA_HILLS = 31;
        const MEGA_TAIGA = 32;
        const MEGA_TAIGA_HILLS = 33;
        const EXTREME_HILLS_PLUS = 34;
        const SAVANNA = 35;
        const SAVANNA_PLATEAU = 36;
        const MESA = 37;
        const MESA_PLATEAU_F = 38;         // mesaRock
        const MESA_PLATEAU = 39;           // mesaClearRock

        /* mutated variants (baseId + 128, exactly like RegionHillsLayer) */
        const SUNFLOWER_PLAINS = 129;
        const DESERT_M = 130;
        const EXTREME_HILLS_M = 131;
        const FLOWER_FOREST = 132;
        const TAIGA_M = 133;
        const SWAMPLAND_M = 134;
        const ICE_PLAINS_SPIKES = 140;
        const JUNGLE_M = 149;
        const JUNGLE_EDGE_M = 151;
        const BIRCH_FOREST_M = 155;
        const BIRCH_FOREST_HILLS_M = 156;
        const ROOFED_FOREST_M = 157;
        const COLD_TAIGA_M = 158;
        const COLD_TAIGA_HILLS_M = 159;
        const MEGA_TAIGA_M = 160;
        const MEGA_TAIGA_HILLS_M = 161;
        const EXTREME_HILLS_PLUS_M = 162;
        const SAVANNA_M = 163;
        const SAVANNA_PLATEAU_M = 164;
        const MESA_BRYCE = 165;
        const MESA_PLATEAU_F_M = 166;
        const MESA_PLATEAU_M = 167;

        const MAX_BIOMES = 256;

        /* PE Biome::BiomeType enum - values decoded from the subclass
         * constructors (ExtremeHillsBiome.cpp:539 type=2, ForestBiome.cpp:580
         * type=4, IceBiome.cpp:231 type=6, JungleBiome.cpp:334 type=7,
         * MesaBiome.cpp:592 type=8, MushroomIslandBiome.cpp:22 type=9,
         * PlainsBiome.cpp:426 type=0xb, SavannaBiome.cpp:210 type=0xd,
         * StoneBeachBiome.cpp:17 type=0xe, SwampBiome.cpp:220 type=0xf,
         * TaigaBiome.cpp:572 type=0x10, HellBiome.cpp:33 type=5) and the
         * inlined base-ctor calls in initBiomes (ocean 0 -> 10, river 7 ->
         * 0xc, theEnd 9 -> 0x11, frozenOcean 10 -> 10, frozenRiver 11 ->
         * 0xc, deepOcean 24 -> 10). Beach/cold beach ctor args were lost to
         * decompiler dead-code removal; they get NORMAL(0).
         *
         * These values matter because Biome::isSame (0x00598464) compares
         * getBiomeType() equality - the whole biome FAMILY, not the id. */
        const TYPE_NORMAL = 0;
        const TYPE_DESERT = 1;
        const TYPE_EXTREME_HILLS = 2;
        const TYPE_EDGE = 3;           // unused in 0.14.3
        const TYPE_FOREST = 4;
        const TYPE_HELL = 5;
        const TYPE_ICE = 6;
        const TYPE_JUNGLE = 7;
        const TYPE_MESA = 8;
        const TYPE_MUSHROOM = 9;
        const TYPE_OCEAN = 10;
        const TYPE_PLAINS = 11;
        const TYPE_RIVER = 12;
        const TYPE_SAVANNA = 13;
        const TYPE_STONE_BEACH = 14;
        const TYPE_SWAMP = 15;
        const TYPE_TAIGA = 16;
        const TYPE_THE_END = 17;

        /* Biome::getTemperatureCategory (0x005816d0): temp < 0.2 -> 1,
         * temp < 1.0 -> 2, else 3. BiomeEdgeLayer treats category 2 (MEDIUM)
         * as the wildcard that any temperature may border. */
        const TEMP_OCEAN = 1;
        const TEMP_MEDIUM = 2;
        const TEMP_WARM = 3;

        /** Biome::DEFAULT_WATER_COLOR (value lost; desktop 1.8 = 0x3F76E4) */
        const DEFAULT_WATER_COLOR = 0x3F76E4;

        /** @var Biome[] */
        private static $biomes = [];

        /** @var bool */
        private static $inited = false;

        /* old-generator compatibility state */
        /** @var int */
        protected $id = 0;
        /** @var bool */
        private $registered = false;
        /** @var Populator[] */
        private $populators = [];
        /** @var int[] */
        private $groundCover = [];
        /** @var int|float */
        private $minElevation = 63;
        /** @var int|float */
        private $maxElevation = 74;
        /** @var float */
        protected $grassColor = 0;
        /** @var float */
        protected $rainfall = 0.5;
        /** @var float */
        protected $temperature = 0.5;

        /* 0.14.3 registry data */
        private $name = "";
        private $waterColor = self::DEFAULT_WATER_COLOR;
        private $leafColor = 0x48B518;
        private $oddColor = null;
        private $depth = 0.1;
        private $scale = 0.3;
        private $snowCovered = false;
        private $noRain = false;
        private $biomeType = self::TYPE_NORMAL;
        private $baseId = -1; // for mutated variants

        /** @var int */
        private $topBlock = Block::GRASS;
        /** @var int */
        private $topBlockData = 0;
        /** @var int */
        private $fillerBlock = Block::DIRT;
        /** @var int */
        private $fillerBlockData = 0;

        /* decoration data used by Normal2 (densities follow the structure of
         * the 0.14.3 biome decorate() functions) */
        /** @var int|null tree type constant (TREE_*) or null for no trees */
        private $treeType = null;
        /** @var int tree placement attempts per chunk grid */
        private $treeDensity = 0;
        /** @var int|null secondary (big) tree type */
        private $bigTreeType = null;
        /** @var int 1-in-N chance per placement to use the big tree */
        private $bigTreeChance = 0;
        /** @var int tall grass placement attempts */
        private $tallGrassDensity = 0;
        /** @var int flower placement attempts */
        private $flowerDensity = 0;
        /** @var int cactus placement attempts */
        private $cactusDensity = 0;
        /** @var int dead bush placement attempts */
        private $deadBushDensity = 0;
        /** @var int sugar cane placement attempts */
        private $sugarcaneDensity = 0;
        /** @var int lily pad placement attempts (swampland) */
        private $lilyPadDensity = 0;
        /** @var int mushroom placement attempts */
        private $mushroomDensity = 0;
        /** @var int melon placement attempts (jungle) */
        private $melonDensity = 0;
        /** @var bool true -> snow layers are placed on the surface */
        private $snowLayer = false;

        /* tree type constants used by the new decorator */
        const TREE_OAK = 0;
        const TREE_BIRCH = 1;
        const TREE_SPRUCE = 2;
        const TREE_JUNGLE = 3;
        const TREE_JUNGLE_BIG = 4;
        const TREE_ACACIA = 5;
        const TREE_BIG_OAK = 6;
        const TREE_MEGA_SPRUCE = 7;
        const TREE_MEGA_JUNGLE = 8;

        /**
         * Biome::initBiomes() - registry setup, order preserved from the
         * decompilation.
         */
        public static function init(){
                if(self::$inited){
                        return;
                }
                self::$inited = true;

                /* [id, name, grassColor, temperature, downfall, depth, scale,
                 * biomeType, flags, treeType, treeDensity] - see the individual
                 * registrations below for the full decoration data */
                self::$biomes = [];

                // id 0 Ocean (no grass colour in the original)
                self::r(self::OCEAN, "Ocean", 0, 0.5, 0.5, -0.5, 0.1, self::TYPE_OCEAN, ["heights" => "OCEAN", "top" => Block::GRAVEL, "filler" => Block::GRAVEL]);
                self::r(self::PLAINS, "Plains", 0x8DB360, 0.8, 0.4, 0.125, 0.05, self::TYPE_PLAINS, ["heights" => "LOWLANDS", "tallgrass" => 10, "flower" => 4]);
                self::r(self::DESERT, "Desert", 0xFA9418, 2.0, 0.0, 0.125, 0.05, self::TYPE_DESERT, ["norain" => true, "heights" => "LOWLANDS", "top" => Block::SAND, "filler" => Block::SAND, "fillerData" => 0, "cactus" => 2, "deadbush" => 1]);
                self::r(self::MOUNTAINS, "Extreme Hills", 0x608040, 0.2, 0.3, 1.0, 0.5, self::TYPE_EXTREME_HILLS, ["heights" => "EXTREME", "tree" => self::TREE_SPRUCE, "treeDensity" => 1, "tallgrass" => 3]);
                self::r(self::FOREST, "Forest", 0x056621, 0.7, 0.8, 0.1, 0.3, self::TYPE_FOREST, ["heights" => "DEFAULT", "tree" => self::TREE_OAK, "treeDensity" => 5, "bigTree" => [self::TREE_BIG_OAK, 20], "tallgrass" => 3, "flower" => 2, "mushroom" => 1]);
                self::r(self::TAIGA, "Taiga", 0x86B783, 0.25, 0.8, 0.2, 0.2, self::TYPE_TAIGA, ["heights" => "TAIGA", "tree" => self::TREE_SPRUCE, "treeDensity" => 5, "tallgrass" => 3, "mushroom" => 1]);
                self::r(self::SWAMP, "Swampland", 0x07F9B2, 0.8, 0.9, -0.2, 0.1, self::TYPE_SWAMP, ["heights" => "SWAMPLAND", "leaf" => 0x8BAF48, "tree" => self::TREE_OAK, "treeDensity" => 2, "tallgrass" => 4, "flower" => 1, "lilypad" => 1, "mushroom" => 1, "sugarcane" => 1]);
                self::r(self::RIVER, "River", 0x0000FF, 0.5, 0.5, -0.5, 0.0, self::TYPE_RIVER, ["heights" => "RIVER", "top" => Block::SAND, "filler" => Block::SAND, "sugarcane" => 1]);
                self::r(self::HELL, "Hell", 0xFF0000, 2.0, 0.0, 0.1, 0.3, self::TYPE_HELL, ["norain" => true, "heights" => "DEFAULT"]);
                self::r(self::SKY, "The End", 0x8080FF, 0.5, 0.5, 0.1, 0.3, self::TYPE_THE_END, ["norain" => true, "heights" => "DEFAULT"]);
                self::r(self::FROZEN_OCEAN, "FrozenOcean", 0x9090A0, 0.0, 0.5, -0.5, 0.1, self::TYPE_OCEAN, ["snow" => true, "heights" => "OCEAN", "top" => Block::GRAVEL, "filler" => Block::GRAVEL]);
                self::r(self::FROZEN_RIVER, "FrozenRiver", 0xA0A0FF, 0.0, 0.5, -0.5, 0.0, self::TYPE_RIVER, ["snow" => true, "heights" => "RIVER", "top" => Block::SAND, "filler" => Block::SAND]);
                self::r(self::ICE_PLAINS, "Ice Plains", 0xFFFFFF, 0.0, 0.5, 0.125, 0.05, self::TYPE_ICE, ["snow" => true, "snowlayer" => true, "heights" => "LOWLANDS", "tree" => self::TREE_SPRUCE, "treeDensity" => 1, "tallgrass" => 1]);
                self::r(self::ICE_MOUNTAINS, "Ice Mountains", 0xA0A0A0, 0.0, 0.5, 0.45, 0.3, self::TYPE_ICE, ["snow" => true, "snowlayer" => true, "heights" => "MOUNTAINS"]);
                self::r(self::MUSHROOM_ISLAND, "MushroomIsland", 0xFF00FF, 0.9, 1.0, 0.2, 0.3, self::TYPE_MUSHROOM, ["heights" => "MUSHROOM", "mycelium" => true, "mushroom" => 4]);
                self::r(self::MUSHROOM_ISLAND_SHORE, "MushroomIslandShore", 0xA000FF, 0.9, 1.0, 0.0, 0.025, self::TYPE_MUSHROOM, ["heights" => "BEACH", "mycelium" => true, "mushroom" => 1]);
                self::r(self::BEACH, "Beach", 0xFADE55, 0.8, 0.4, 0.0, 0.025, self::TYPE_NORMAL, ["heights" => "BEACH", "top" => Block::SAND, "filler" => Block::SAND, "sugarcane" => 1]);
                self::r(self::DESERT_HILLS, "DesertHills", 0xD25F12, 2.0, 0.0, 0.45, 0.3, self::TYPE_DESERT, ["norain" => true, "heights" => "MOUNTAINS", "top" => Block::SAND, "filler" => Block::SAND, "cactus" => 1, "deadbush" => 1]);
                self::r(self::FOREST_HILLS, "ForestHills", 0x22551C, 0.7, 0.8, 0.45, 0.3, self::TYPE_FOREST, ["heights" => "MOUNTAINS", "tree" => self::TREE_OAK, "treeDensity" => 4, "tallgrass" => 2, "flower" => 1]);
                self::r(self::TAIGA_HILLS, "TaigaHills", 0x86B783, 0.25, 0.8, 0.45, 0.3, self::TYPE_TAIGA, ["leaf" => 0x4EBA31, "heights" => "MOUNTAINS", "tree" => self::TREE_SPRUCE, "treeDensity" => 4, "tallgrass" => 2]);
                self::r(self::SMALL_MOUNTAINS, "Extreme Hills Edge", 0x72789A, 0.2, 0.3, 0.8, 0.4, self::TYPE_EXTREME_HILLS, ["heights" => "EXTREME80", "tree" => self::TREE_SPRUCE, "treeDensity" => 1, "tallgrass" => 2]);
                self::r(self::JUNGLE, "Jungle", 0x59C93C, 0.95, 0.9, 0.2, 0.2, self::TYPE_JUNGLE, ["leaf" => 0x537B09, "heights" => "DEFAULT", "tree" => self::TREE_JUNGLE, "treeDensity" => 8, "bigTree" => [self::TREE_MEGA_JUNGLE, 10], "tallgrass" => 8, "flower" => 2, "melon" => 1, "sugarcane" => 1, "cocoa" => true]);
                self::r(self::JUNGLE_HILLS, "JungleHills", 0x59C93C, 0.95, 0.9, 0.45, 0.3, self::TYPE_JUNGLE, ["leaf" => 0x537B09, "heights" => "MOUNTAINS", "tree" => self::TREE_JUNGLE, "treeDensity" => 6, "tallgrass" => 4, "melon" => 1]);
                self::r(self::JUNGLE_EDGE, "JungleEdge", 0x59C93C, 0.95, 0.8, 0.2, 0.2, self::TYPE_JUNGLE, ["leaf" => 0x537B09, "heights" => "DEFAULT", "tree" => self::TREE_OAK, "treeDensity" => 3, "tallgrass" => 4, "melon" => 1]);
                self::r(self::DEEP_OCEAN, "Deep Ocean", 0x8EB971, 0.5, 0.5, -1.0, 0.1, self::TYPE_OCEAN, ["heights" => "DEEP_OCEAN", "top" => Block::GRAVEL, "filler" => Block::GRAVEL]);
                self::r(self::STONE_BEACH, "Stone Beach", 0xA2A284, 0.2, 0.3, 0.1, 0.8, self::TYPE_STONE_BEACH, ["heights" => "STONE_BEACH", "top" => Block::STONE, "filler" => Block::STONE]);
                self::r(self::COLD_BEACH, "Cold Beach", 0xFAF0C0, 0.05, 0.3, 0.0, 0.025, self::TYPE_NORMAL, ["snow" => true, "snowlayer" => true, "heights" => "BEACH", "top" => Block::SAND, "filler" => Block::SAND]);
                self::r(self::BIRCH_FOREST, "Birch Forest", 0x88BB67, 0.6, 0.6, 0.1, 0.3, self::TYPE_FOREST, ["heights" => "DEFAULT", "tree" => self::TREE_BIRCH, "treeDensity" => 5, "tallgrass" => 3, "flower" => 1]);
                self::r(self::BIRCH_FOREST_HILLS, "Birch Forest Hills", 0x88BB67, 0.6, 0.6, 0.45, 0.3, self::TYPE_FOREST, ["heights" => "MOUNTAINS", "tree" => self::TREE_BIRCH, "treeDensity" => 4, "tallgrass" => 2]);
                self::r(self::ROOFED_FOREST, "Roofed Forest", 0x40511A, 0.7, 0.8, 0.1, 0.3, self::TYPE_FOREST, ["heights" => "DEFAULT", "tree" => self::TREE_BIG_OAK, "treeDensity" => 4, "tallgrass" => 2, "mushroom" => 2]);
                self::r(self::COLD_TAIGA, "Cold Taiga", 0x243F36, -0.5, 0.4, 0.2, 0.2, self::TYPE_TAIGA, ["snow" => true, "snowlayer" => true, "odd" => 0xFFFFFF, "leaf" => 0x4EBA31, "heights" => "TAIGA", "tree" => self::TREE_SPRUCE, "treeDensity" => 4, "tallgrass" => 2]);
                self::r(self::COLD_TAIGA_HILLS, "Cold Taiga Hills", 0x243F36, -0.5, 0.4, 0.45, 0.3, self::TYPE_TAIGA, ["snow" => true, "snowlayer" => true, "odd" => 0xFFFFFF, "leaf" => 0x4EBA31, "heights" => "MOUNTAINS", "tree" => self::TREE_SPRUCE, "treeDensity" => 3, "tallgrass" => 1]);
                self::r(self::MEGA_TAIGA, "Mega Taiga", 0x86B783, 0.3, 0.8, 0.2, 0.2, self::TYPE_TAIGA, ["leaf" => 0x4EBA31, "heights" => "TAIGA", "tree" => self::TREE_MEGA_SPRUCE, "treeDensity" => 4, "tallgrass" => 2, "mushroom" => 2, "mossstone" => 2]);
                self::r(self::MEGA_TAIGA_HILLS, "Mega Taiga Hills", 0x86B783, 0.3, 0.8, 0.45, 0.3, self::TYPE_TAIGA, ["leaf" => 0x4EBA31, "heights" => "MOUNTAINS", "tree" => self::TREE_MEGA_SPRUCE, "treeDensity" => 3, "tallgrass" => 2, "mossstone" => 1]);
                self::r(self::EXTREME_HILLS_PLUS, "Extreme Hills+", 0x608040, 0.2, 0.3, 1.0, 0.5, self::TYPE_EXTREME_HILLS, ["heights" => "EXTREME", "tree" => self::TREE_SPRUCE, "treeDensity" => 2, "tallgrass" => 2]);
                self::r(self::SAVANNA, "Savanna", 0xBDB25F, 1.2, 0.0, 0.125, 0.05, self::TYPE_SAVANNA, ["norain" => true, "heights" => "LOWLANDS", "tree" => self::TREE_ACACIA, "treeDensity" => 1, "tallgrass" => 12, "flower" => 1]);
                self::r(self::SAVANNA_PLATEAU, "Savanna Plateau", 0xA79D64, 1.2, 0.0, 0.9, 0.05, self::TYPE_SAVANNA, ["norain" => true, "heights" => "HIGHLANDS", "tree" => self::TREE_ACACIA, "treeDensity" => 1, "tallgrass" => 8]);
                self::r(self::MESA, "Mesa", 0xD94515, 2.0, 0.0, 0.9, 0.05, self::TYPE_MESA, ["norain" => true, "heights" => "HIGHLANDS", "top" => Block::SAND, "topData" => 1, "filler" => Block::SAND, "fillerData" => 1, "cactus" => 1, "deadbush" => 1]);
                self::r(self::MESA_PLATEAU_F, "Mesa Plateau F", 0xB09765, 2.0, 0.0, 0.9, 0.05, self::TYPE_MESA, ["norain" => true, "heights" => "HIGHLANDS", "top" => Block::SAND, "topData" => 1, "filler" => Block::SAND, "fillerData" => 1, "tree" => self::TREE_OAK, "treeDensity" => 2, "deadbush" => 1]);
                self::r(self::MESA_PLATEAU, "Mesa Plateau", 0xCA8C65, 2.0, 0.0, 0.9, 0.05, self::TYPE_MESA, ["norain" => true, "heights" => "HIGHLANDS", "top" => Block::SAND, "topData" => 1, "filler" => Block::SAND, "fillerData" => 1, "cactus" => 1, "deadbush" => 1]);

                /* mutated variants - createMutatedCopy(id | 128): copies of the
                 * base biome with the mutated name and slight height tweaks
                 * (MutatedBiome adjusts depth/scale like the desktop edition) */
                self::mut(self::SUNFLOWER_PLAINS, "Sunflower Plains", self::PLAINS, 0.125, 0.05);
                self::mut(self::DESERT_M, "Desert M", self::DESERT, 0.125, 0.05, ["lake" => true]);
                self::mut(self::EXTREME_HILLS_M, "Extreme Hills M", self::MOUNTAINS, 1.0, 0.5);
                self::mut(self::FLOWER_FOREST, "Flower Forest", self::FOREST, 0.1, 0.3, ["flower" => 8]);
                self::mut(self::TAIGA_M, "Taiga M", self::TAIGA, 0.45, 0.3);
                self::mut(self::SWAMPLAND_M, "Swampland M", self::SWAMP, -0.2, 0.1);
                self::mut(self::ICE_PLAINS_SPIKES, "Ice Plains Spikes", self::ICE_PLAINS, 0.125, 0.05, ["spikes" => true]);
                self::mut(self::JUNGLE_M, "Jungle M", self::JUNGLE, 0.2, 0.4);
                self::mut(self::JUNGLE_EDGE_M, "Jungle Edge M", self::JUNGLE_EDGE, 0.2, 0.2);
                self::mut(self::BIRCH_FOREST_M, "Birch Forest M", self::BIRCH_FOREST, 0.1, 0.3);
                self::mut(self::BIRCH_FOREST_HILLS_M, "Birch Forest Hills M", self::BIRCH_FOREST_HILLS, 0.45, 0.3);
                self::mut(self::ROOFED_FOREST_M, "Roofed Forest M", self::ROOFED_FOREST, 0.1, 0.3);
                self::mut(self::COLD_TAIGA_M, "Cold Taiga M", self::COLD_TAIGA, 0.45, 0.3);
                /* NOTE: no "Cold Taiga Hills M" (159) - createMutatedCopy
                 * (Biome.cpp:1340-1506) has no taigaColdHills entry, so a
                 * mutation spot on Cold Taiga Hills keeps the base id 31 in
                 * vanilla (RegionHillsLayer.cpp:181-189 writes c+128 only
                 * when getBiome(c+128) exists). */
                self::mut(self::MEGA_TAIGA_M, "Mega Taiga M", self::MEGA_TAIGA, 0.2, 0.2);
                self::mut(self::MEGA_TAIGA_HILLS_M, "Mega Taiga Hills M", self::MEGA_TAIGA_HILLS, 0.45, 0.3);
                self::mut(self::EXTREME_HILLS_PLUS_M, "Extreme Hills+ M", self::EXTREME_HILLS_PLUS, 1.0, 0.5);
                self::mut(self::SAVANNA_M, "Savanna M", self::SAVANNA, 0.125, 0.05);
                self::mut(self::SAVANNA_PLATEAU_M, "Savanna Plateau M", self::SAVANNA_PLATEAU, 0.9, 0.05);
                self::mut(self::MESA_BRYCE, "Mesa (Bryce)", self::MESA, 0.125, 0.05, ["bryce" => true]);
                self::mut(self::MESA_PLATEAU_F_M, "Mesa Plateau F M", self::MESA_PLATEAU_F, 0.9, 0.05);
                self::mut(self::MESA_PLATEAU_M, "Mesa Plateau M", self::MESA_PLATEAU, 0.9, 0.05);

                self::attachDefaultPopulators();
        }

        /**
         * Attaches classic populators (trees, grass, flowers ...) matching each
         * biome's decoration data, so the legacy generator ("normal_old") keeps
         * decorating with the new registry. Normal2 does not use these - it
         * implements the 0.14.3 decorate structure itself.
         */
        private static function attachDefaultPopulators(){
                foreach(self::$biomes as $biome){
                        $tree = $biome->getTreeType();
                        if($tree !== null and $biome->getTreeDensity() > 0){
                                switch($tree){
                                        case self::TREE_BIRCH:
                                                $sapling = \pocketmine\block\Sapling::BIRCH;
                                                break;
                                        case self::TREE_SPRUCE:
                                        case self::TREE_MEGA_SPRUCE:
                                                $sapling = \pocketmine\block\Sapling::SPRUCE;
                                                break;
                                        case self::TREE_JUNGLE:
                                        case self::TREE_MEGA_JUNGLE:
                                                $sapling = \pocketmine\block\Sapling::JUNGLE;
                                                break;
                                        case self::TREE_ACACIA:
                                                $sapling = \pocketmine\block\Sapling::ACACIA;
                                                break;
                                        default:
                                                $sapling = \pocketmine\block\Sapling::OAK;
                                                break;
                                }

                                $trees = new \pocketmine\level\generator\populator\Tree($sapling);
                                $trees->setBaseAmount($biome->getTreeDensity() < 3 ? $biome->getTreeDensity() : 3);
                                $biome->addPopulator($trees);
                        }

                        if($biome->getTallGrassDensity() > 0){
                                $tallGrass = new \pocketmine\level\generator\populator\TallGrass();
                                $tallGrass->setBaseAmount(min($biome->getTallGrassDensity(), 6));
                                $biome->addPopulator($tallGrass);
                        }

                        if($biome->getFlowerDensity() > 0){
                                $flowers = new \pocketmine\level\generator\populator\Flower();
                                $flowers->setBaseAmount(min($biome->getFlowerDensity(), 3));
                                $biome->addPopulator($flowers);
                        }

                        if($biome->getCactusDensity() > 0){
                                $cactus = new \pocketmine\level\generator\populator\Cactus();
                                $cactus->setBaseAmount($biome->getCactusDensity());
                                $biome->addPopulator($cactus);
                        }

                        if($biome->getDeadBushDensity() > 0){
                                $deadBush = new \pocketmine\level\generator\populator\DeadBush();
                                $deadBush->setBaseAmount($biome->getDeadBushDensity());
                                $biome->addPopulator($deadBush);
                        }
                }
        }

        /**
         * Registers a base biome with its full 0.14.3 data set.
         *
         * @param int    $id
         * @param string $name
         * @param int    $grassColor
         * @param float  $temperature
         * @param float  $downfall
         * @param float  $depth
         * @param float  $scale
         * @param int    $biomeType
         * @param array  $extra
         */
        private static function r($id, $name, $grassColor, $temperature, $downfall, $depth, $scale, $biomeType, array $extra = []){
                $biome = new Biome();

                $biome->id = $id;
                $biome->name = $name;
                $biome->grassColor = $grassColor;
                $biome->temperature = $temperature;
                $biome->rainfall = $downfall;
                $biome->depth = $depth;
                $biome->scale = $scale;
                $biome->biomeType = $biomeType;
                $biome->baseId = $id;
                $biome->registered = true;

                if(isset($extra["norain"])) $biome->noRain = true;
                if(isset($extra["snow"])) $biome->snowCovered = true;
                if(isset($extra["snowlayer"])) $biome->snowLayer = true;
                if(isset($extra["leaf"])) $biome->leafColor = $extra["leaf"];
                if(isset($extra["odd"])) $biome->oddColor = $extra["odd"];
                if(isset($extra["top"])) $biome->topBlock = $extra["top"];
                if(isset($extra["topData"])) $biome->topBlockData = $extra["topData"];
                if(isset($extra["filler"])) $biome->fillerBlock = $extra["filler"];
                if(isset($extra["fillerData"])) $biome->fillerBlockData = $extra["fillerData"];
                if(isset($extra["mycelium"])){
                        $biome->topBlock = Block::MYCELIUM; // 0.14 block id 110
                }

                if(isset($extra["tree"])) $biome->treeType = $extra["tree"];
                if(isset($extra["treeDensity"])) $biome->treeDensity = $extra["treeDensity"];
                if(isset($extra["bigTree"])){
                        $biome->bigTreeType = $extra["bigTree"][0];
                        $biome->bigTreeChance = $extra["bigTree"][1];
                }
                if(isset($extra["tallgrass"])) $biome->tallGrassDensity = $extra["tallgrass"];
                if(isset($extra["flower"])) $biome->flowerDensity = $extra["flower"];
                if(isset($extra["cactus"])) $biome->cactusDensity = $extra["cactus"];
                if(isset($extra["deadbush"])) $biome->deadBushDensity = $extra["deadbush"];
                if(isset($extra["sugarcane"])) $biome->sugarcaneDensity = $extra["sugarcane"];
                if(isset($extra["lilypad"])) $biome->lilyPadDensity = $extra["lilypad"];
                if(isset($extra["mushroom"])) $biome->mushroomDensity = $extra["mushroom"];
                if(isset($extra["melon"])) $biome->melonDensity = $extra["melon"];

                // per-biome extras kept as data markers for the generator
                foreach(["lake" => false, "spikes" => false, "bryce" => false, "cocoa" => false, "mossstone" => 0] as $key => $default){
                        if(isset($extra[$key])){
                                $biome->setExtra($key, $extra[$key]);
                        }
                }

                self::$biomes[$id] = $biome;

                // old-generator compatibility: ground cover from surface blocks
                $biome->groundCover = [$biome->topBlock, $biome->fillerBlock, $biome->fillerBlock, $biome->fillerBlock];
                $biome->minElevation = (int) min(63, 63 + $depth * 24);
                $biome->maxElevation = (int) max(63, 63 + $depth * 24 + 8);
        }

        /**
         * Registers a mutated variant: a copy of the base biome with a new id,
         * the mutated name and adjusted depth/scale (Biome::createMutatedCopy).
         *
         * @param int    $id
         * @param string $name
         * @param int    $baseId
         * @param float  $depth
         * @param float  $scale
         * @param array  $overrides
         */
        private static function mut($id, $name, $baseId, $depth, $scale, array $overrides = []){
                $biome = clone self::$biomes[$baseId];

                $biome->id = $id;
                $biome->name = $name;
                $biome->depth = $depth;
                $biome->scale = $scale;
                $biome->baseId = $baseId;
                $biome->registered = true;

                if(isset($overrides["flower"])){
                        $biome->flowerDensity = $overrides["flower"];
                }

                self::$biomes[$id] = $biome;
        }

        /** @var array extra data markers */
        private $extra = [];

        /**
         * @param string $key
         * @param mixed  $value
         */
        public function setExtra($key, $value){
                $this->extra[$key] = $value;
        }

        /**
         * @param string $key
         *
         * @return mixed|null
         */
        public function getExtra($key){
                return isset($this->extra[$key]) ? $this->extra[$key] : null;
        }

        /**
         * Biome::getBiome(int, Biome*) - addr 0x0059740c: ids above 255 fall
         * back to ocean; unregistered ids fall back to $default.
         *
         * @param int $id
         *
         * @return Biome
         */
        public static function getBiome($id){
                if($id > 0xFF){
                        return self::$biomes[self::OCEAN];
                }

                return isset(self::$biomes[$id]) ? self::$biomes[$id] : self::$biomes[self::OCEAN];
        }

        /**
         * @param int $id
         *
         * @return Biome|null
         */
        public static function getBiomeOrNull($id){
                if($id < 0 or $id > 0xFF){
                        return ($id > 0xFF) ? self::$biomes[self::OCEAN] : null;
                }

                return isset(self::$biomes[$id]) ? self::$biomes[$id] : null;
        }

        /**
         * @return Biome[]
         */
        public static function getBiomes(){
                return self::$biomes;
        }

        /* ------------------------------------------------------------------
         * old generator compatibility API (Normal.php, populators)
         * ----------------------------------------------------------------*/

        /**
         * @deprecated kept for the old biome subclasses
         *
         * @param int    $id
         * @param Biome  $biome
         */
        protected static function register($id, Biome $biome){
                if(!isset(self::$biomes[$id])){
                        self::$biomes[$id] = $biome;
                        $biome->setId($id);
                }
        }

        public function setId($id){
                if(!$this->registered){
                        $this->registered = true;
                        $this->id = $id;
                        $this->baseId = $id;
                }
        }

        public function getId(){
                return $this->id;
        }

        /**
         * NOTE: the return type must stay `: string` for the legacy biome
         * subclasses (normal/biome/*.php) which also declare it, and PHP 7.0
         * requires child signatures to match exactly.
         *
         * @return string
         */
        public function getName() : string{
                return $this->name !== "" ? $this->name : get_class($this);
        }

        public function clearPopulators(){
                $this->populators = [];
        }

        public function addPopulator(Populator $populator){
                $this->populators[] = $populator;
        }

        /**
         * @return Populator[]
         */
        public function getPopulators(){
                return $this->populators;
        }

        public function populateChunk(ChunkManager $level, $chunkX, $chunkZ, Random $random){
                foreach($this->populators as $populator){
                        $populator->populate($level, $chunkX, $chunkZ, $random);
                }
        }

        public function getMinElevation(){
                return $this->minElevation;
        }

        public function getMaxElevation(){
                return $this->maxElevation;
        }

        public function setElevation($min, $max){
                $this->minElevation = $min;
                $this->maxElevation = $max;
        }

        /**
         * @return int[]
         */
        public function getGroundCover(){
                return $this->groundCover;
        }

        /**
         * @param int[] $covers
         */
        public function setGroundCover(array $covers){
                $this->groundCover = $covers;
        }

        /**
         * The biome colour sent to 0.14 clients in chunk packets: the
         * reconstructed 0.14.3 grass colour.
         *
         * @return int
         */
        public function getColor(){
                return $this->grassColor;
        }

        public function getTemperature(){
                return $this->temperature;
        }

        public function getRainfall(){
                return $this->rainfall;
        }

        /**
         * Biome::getGrassColor(BlockPos const&) - addr 0x005977f8 and the
         * subclass overrides, i.e. the colour actually used for the
         * per-column grass colours the server sends to 0.14 clients:
         *
         *   base biomes      bilinear grass-colormap lookup on the clamped
         *                     temperature/downfall (FoliageColor::grassColor)
         *   Swampland (+M)   PerlinSimplexNoise(x*0.0225, z*0.0225) < -0.1
         *                     ? 0x4C763C : 0x6A7039   (SwampBiome override)
         *   the Mesa family  0x90814D constant (MesaBiome override)
         *   mutated variants delegate to their base biome
         *                     (MutatedBiome::getGrassColor)
         *
         * @param int $x block position
         * @param int $z
         *
         * @return int 0xRRGGBB
         */
        public function getGrassColorAt($x, $z){
                $base = $this;
                if($this->baseId !== -1){
                        $b = Biome::getBiome($this->baseId);
                        if($b !== null){
                                $base = $b;
                        }
                }

                $id = $base->getId();

                if($id === self::SWAMP){
                        /* SwampBiome::getGrassColor - the biome noise (seed
                         * 0x929, 1 octave) sampled at x/z * 0.0225 */
                        $n = \pocketmine\level\generator\mcpe\FoliageColor::biomeNoise()->getValue2D(
                                \pocketmine\level\generator\mcpe\F32::f32($x * 0.0225),
                                \pocketmine\level\generator\mcpe\F32::f32($z * 0.0225));
                        return $n < -0.1 ? 0x4C763C : 0x6A7039;
                }

                if($id === self::MESA or $id === self::MESA_PLATEAU_F or $id === self::MESA_PLATEAU){
                        /* MesaBiome::getGrassColor - constant 0x90814D */
                        return 0x90814D;
                }

                /* Biome::getGrassColor: clamp temperature and downfall to
                 * [0, 1], then the colormap corners */
                $t = $base->getTemperature();
                $d = $base->getRainfall();
                if($t < 0.0){ $t = 0.0; }elseif($t > 1.0){ $t = 1.0; }
                if($d < 0.0){ $d = 0.0; }elseif($d > 1.0){ $d = 1.0; }

                return \pocketmine\level\generator\mcpe\FoliageColor::grassColor($t, $d);
        }

        /**
         * The leaf colours (Biome::getFoliageColor, the setLeafColor data
         * of initBiomes, the swamp/mesa overrides). Old PE leaf textures are
         * pre-coloured, so this is used for the registry API only.
         *
         * @return int 0xRRGGBB
         */
        public function getFoliageColorAt(){
                $base = $this;
                if($this->baseId !== -1){
                        $b = Biome::getBiome($this->baseId);
                        if($b !== null){
                                $base = $b;
                        }
                }

                $id = $base->getId();
                if($id === self::SWAMP){
                        return 0x6A7039;
                }
                if($id === self::MESA or $id === self::MESA_PLATEAU_F or $id === self::MESA_PLATEAU){
                        return 0xAEA42A;
                }

                $t = $base->getTemperature();
                $d = $base->getRainfall();
                if($t < 0.0){ $t = 0.0; }elseif($t > 1.0){ $t = 1.0; }
                if($d < 0.0){ $d = 0.0; }elseif($d > 1.0){ $d = 1.0; }

                return \pocketmine\level\generator\mcpe\FoliageColor::foliageColor($t, $d);
        }

        /* ------------------------------------------------------------------
         * 0.14.3 data getters
         * ----------------------------------------------------------------*/

        /**
         * @return string
         */
        public function getLabel(){
                return $this->getName();
        }

        /**
         * @return float
         */
        public function getDepth(){
                return $this->depth;
        }

        /**
         * @return float
         */
        public function getScale(){
                return $this->scale;
        }

        /**
         * @return int
         */
        public function getLeafColor(){
                return $this->leafColor;
        }

        /**
         * @return int|null
         */
        public function getOddColor(){
                return $this->oddColor;
        }

        /**
         * @return int
         */
        public function getWaterColor(){
                return $this->waterColor;
        }

        /**
         * @return bool
         */
        public function isSnowCovered(){
                return $this->snowCovered;
        }

        /**
         * @return bool
         */
        public function hasNoRain(){
                return $this->noRain;
        }

        /**
         * @return bool
         */
        public function isHumid(){
                return $this->rainfall >= 0.85;
        }

        /**
         * @return int
         */
        public function getBiomeType(){
                return $this->biomeType;
        }

        /**
         * Biome::getTemperatureCategory - addr 0x005816d0.
         *
         * temp < 0.2 -> 1 (OCEAN/coldest), temp < 1.0 -> 2 (MEDIUM),
         * temp >= 1.0 -> 3 (WARM).
         *
         * @return int
         */
        public function getTemperatureCategory(){
                if($this->temperature < 0.2){
                        return self::TEMP_OCEAN;
                }

                return $this->temperature < 1.0 ? self::TEMP_MEDIUM : self::TEMP_WARM;
        }

        /**
         * Biome::isSame - addr 0x00598464: same object or equal biome TYPE
         * (the biome family: forest covers forest/forest hills/birch/roofed,
         * taiga covers cold+mega taiga, ocean covers deep/frozen ocean ...).
         * Layer::_isSame (0x0060f...) keeps its own id-equality + the
         * mesaRock(38) <-> mesaClearRock(39) special case on top of this.
         *
         * @param Biome $other
         *
         * @return bool
         */
        public function isSame(Biome $other){
                return $this->biomeType === $other->biomeType;
        }

        /**
         * @return int
         */
        public function getTopBlock(){
                return $this->topBlock;
        }

        /**
         * @return int
         */
        public function getTopBlockData(){
                return $this->topBlockData;
        }

        /**
         * @return int
         */
        public function getFillerBlock(){
                return $this->fillerBlock;
        }

        /**
         * @return int
         */
        public function getFillerBlockData(){
                return $this->fillerBlockData;
        }

        /**
         * @return int|null
         */
        public function getTreeType(){
                return $this->treeType;
        }

        /**
         * @return int
         */
        public function getTreeDensity(){
                return $this->treeDensity;
        }

        /**
         * @return int|null
         */
        public function getBigTreeType(){
                return $this->bigTreeType;
        }

        /**
         * @return int
         */
        public function getBigTreeChance(){
                return $this->bigTreeChance;
        }

        /**
         * @return int
         */
        public function getTallGrassDensity(){
                return $this->tallGrassDensity;
        }

        /**
         * @return int
         */
        public function getFlowerDensity(){
                return $this->flowerDensity;
        }

        /**
         * @return int
         */
        public function getCactusDensity(){
                return $this->cactusDensity;
        }

        /**
         * @return int
         */
        public function getDeadBushDensity(){
                return $this->deadBushDensity;
        }

        /**
         * @return int
         */
        public function getSugarcaneDensity(){
                return $this->sugarcaneDensity;
        }

        /**
         * @return int
         */
        public function getLilyPadDensity(){
                return $this->lilyPadDensity;
        }

        /**
         * @return int
         */
        public function getMushroomDensity(){
                return $this->mushroomDensity;
        }

        /**
         * @return int
         */
        public function getMelonDensity(){
                return $this->melonDensity;
        }

        /**
         * @return bool
         */
        public function hasSnowLayer(){
                return $this->snowLayer;
        }

        /**
         * @return int
         */
        public function getBaseId(){
                return $this->baseId;
        }
}
