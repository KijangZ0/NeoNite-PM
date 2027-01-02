<?php

/*
 * BiomeDecorator - faithful port of MCPE 0.14.3's decoration pipeline:
 *
 *   BiomeDecorator::decorate(BlockSource*, Random&, Biome*,
 *                            BlockPos const&, bool, float) addr 0x00599620
 *   BiomeDecorator::decorateOres(...)                            0x0059bef0
 *   BiomeDecorator::decorateDepthSpan(...)                       0x0059b954
 *   BiomeDecorator::decorateDepthAverage(...)                    (same file)
 *   BiomeDecorator::_getRandomHeight(...)                        0x00598d38
 *   BiomeDecorator::_getRandomTreePosition(...)                  0x00598ec0
 *   BiomeDecorator::_getRandomSurfacePosition(...)               0x00598ea0
 *   RandomLevelSource::postProcess (the seeding + re-seeding)    0x00644528
 *   RandomLevelSource::loadChunk (the decorate entry point)
 *
 * plus the per-biome decorate() overrides (PlainsBiome::decorate 0x0059b068,
 * ForestBiome, TaigaBiome, DesertBiome, JungleBiome, IceBiome,
 * ExtremeHillsBiome, SavannaBiome, SwampBiome surfaces, MesaBiome's
 * gold-ore decorator) and the feature classes (OreFeature, SandFeature,
 * ClayFeature, TallGrassFeature, FlowerFeature, DoublePlantFeature,
 * CactusFeature, DeadBushFeature, ReedsFeature, PumpkinFeature,
 * TreeFeature/OakFeature/BirchFeature/SpruceFeature/PineFeature/...,
 * SpringFeature, LakeFeature).
 *
 * Random stream notes (verified against the decompilation):
 *  - the chunk decoration Random is seeded with
 *      worldSeed ^ (chunkX * A + chunkZ * B),
 *      A = (mt1 >> 2) * 2 + 1, B = (mt2 >> 2) * 2 + 1,
 *      mt1/mt2 = the first two genrand draws of MT19937(worldSeed)
 *    (RandomLevelSource::postProcess re-seeds with the SAME value before
 *    biome->decorate, so the decoration stream never depends on the
 *    lakes/caves/monster-rooms placed before it).
 *  - the decorated biome is the biome of the chunk's MAX corner
 *    ((chunkX << 4) + 16, (chunkZ << 4) + 16) like the desktop 1.8
 *    "pos.add(16, 0, 16)" rule.
 *
 * The 0.14.3 cave/structure features (LargeCaveFeature, villages,
 * strongholds, scattered features, monster rooms) are NOT ported yet -
 * they run on their own re-seeded randoms in postProcess, so skipping
 * them does not change the decoration stream.
 */

namespace pocketmine\level\generator\mcpe;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\mcpe\FoliageColor;
use pocketmine\level\generator\mcpe\object\SpringFeature;
use pocketmine\level\generator\mcpe\object\TreeFeature;
use pocketmine\level\generator\mcpe\object\OakFeature;
use pocketmine\level\generator\mcpe\object\BirchFeature;
use pocketmine\level\generator\mcpe\object\SpruceFeature;
use pocketmine\level\generator\mcpe\object\PineFeature;
use pocketmine\level\generator\mcpe\object\MegaTreeFeature;
use pocketmine\level\generator\mcpe\object\MegaPineTreeFeature;
use pocketmine\level\generator\mcpe\object\FancyTreeFeature;
use pocketmine\level\generator\mcpe\object\JungleTreeFeature;
use pocketmine\level\generator\mcpe\object\MegaJungleTreeFeature;
use pocketmine\level\generator\mcpe\object\GroundBushFeature;
use pocketmine\level\generator\mcpe\object\SavannaTreeFeature;
use pocketmine\level\generator\mcpe\object\RoofTreeFeature;
use pocketmine\level\generator\mcpe\object\SwampTreeFeature;
use pocketmine\level\generator\mcpe\object\HugeMushroomFeature;
use pocketmine\level\generator\mcpe\object\VinesFeature;
use pocketmine\level\generator\mcpe\populator\Populator;
use pocketmine\level\generator\mcpe\populator\PlainsPopulator;
use pocketmine\level\generator\mcpe\populator\ForestPopulator;
use pocketmine\level\generator\mcpe\populator\TaigaPopulator;
use pocketmine\level\generator\mcpe\populator\JunglePopulator;
use pocketmine\level\generator\mcpe\populator\SavannaPopulator;
use pocketmine\level\generator\mcpe\populator\IcePopulator;
use pocketmine\level\generator\mcpe\populator\DesertPopulator;
use pocketmine\level\generator\mcpe\populator\ExtremeHillsPopulator;

class BiomeDecorator{

        /** @var ChunkManager */
        private $level;
        /** @var \pocketmine\level\generator\biome\layer\BiomeSource */
        private $biomeSource;
        /** @var MTRandomCompat */
        private $random;
        /** @var int chunk origin x (blocks) */
        private $baseX;
        /** @var int chunk origin z (blocks) */
        private $baseZ;
        /** @var int the decorated biome id */
        private $biomeId;
        /** @var int the resolved base biome id (mutated -> base) */
        private $baseBiomeId;
        /** @var int[] per-column biome ids of the chunk (filled by the caller) */
        private $chunkBiomes;

        /**
         * The decorate bool flag RandomLevelSource::postProcess passes
         * to Biome::decorate - the ctor bool:
         *   0 = INFINITE worlds (level.dat Generator 1 - see
         *       MakeInfiniteScreen::setGenerator(1)) - the full
         *       decorate (tall-grass patch after every tree)
         *   1 = the old/finite Generator 0 worlds
         * Normal2 passes ($generatorType === 0) - its layer-chain
         * type 0 is the legacy chain that only the old worlds use.
         * @var bool
         */
        private $legacyDecorate = false;

        public function __construct($biomeSource, $legacyDecorate = false){
                $this->biomeSource = $biomeSource;
                $this->legacyDecorate = $legacyDecorate;
        }

        /* ----------------------------------------------------------------
         * Liquid id helpers.
         *
         * The generator now places FLOWING water/lava (IDs 8 / 10)
         * instead of the still variants (9 / 11) - the world is meant
         * to contain only flowing liquids.  The "or still" checks stay
         * so decoration still works on chunks generated before the
         * switch (and on old saves).
         * ---------------------------------------------------------------- */

        /**
         * @param int $id
         * @return bool true if the id is any water block (flowing 8 or still 9)
         */
        public static function isWaterId($id){
                return $id === Block::WATER or $id === Block::STILL_WATER;
        }

        /**
         * @param int $id
         * @return bool true if the id is any lava block (flowing 10 or still 11)
         */
        public static function isLavaId($id){
                return $id === Block::LAVA or $id === Block::STILL_LAVA;
        }

        /* ---- context accessors for the mcpe/populator/ classes ---- */

        /** @return MTRandomCompat the decoration stream */
        public function getRandom(){
                return $this->random;
        }

        /** @return int the chunk origin x (blocks) */
        public function getBaseX(){
                return $this->baseX;
        }

        /** @return int the chunk origin z (blocks) */
        public function getBaseZ(){
                return $this->baseZ;
        }

        /** @return int the decorated biome id (the chunk's max corner) */
        public function getBiomeId(){
                return $this->biomeId;
        }

        /** @return int the resolved base biome id */
        public function getBaseBiomeId(){
                return $this->baseBiomeId;
        }

        /** @return \pocketmine\level\ChunkManager the populate area */
        public function getLevel(){
                return $this->level;
        }

        /** @return bool the decorate flag (see $legacyDecorate) */
        public function isLegacyWorld(){
                return $this->legacyDecorate;
        }

        /** per-biome decorator field defaults - see BiomeDecorator::BiomeDecorator() */
        const F_SAND = 0;          // 0xec sand patches
        const F_CLAY = 1;          // 0xf0 clay patches
        const F_GRAVEL = 2;        // 0xe8 gravel patches
        const F_HUGE_MUSH = 3;     // 0xf4 huge mushrooms
        const F_TREES = 4;         // 0xcc treesPerChunk (float!)
        const F_FLOWERS = 5;       // 0xd0 flowers
        const F_GRASS = 6;         // 0xd4 tall grass
        const F_DEAD_BUSH = 7;     // 0xd8 dead bushes
        const F_MUSHROOMS = 8;     // 0xdc small mushrooms
        const F_REEDS = 9;         // 0xe0 sugar cane
        const F_CACTUS = 10;       // 0xe4 cacti
        const F_SPRINGS = 11;      // 0xf8 water/lava springs flag

        /** @var array[]|null biome id -> decorator counts */
        private static $profiles = null;

        /* ------------------------------------------------------------------
         * RandomLevelSource::postProcess - addr 0x00644528
         * ----------------------------------------------------------------*/

        /**
         * Full chunk post-processing: the vanilla stream.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random re-seeded with the chunk scramble
         * @param int            $chunkX
         * @param int            $chunkZ
         * @param int            $seed32  the 32-bit level seed
         */
        public function populate(ChunkManager $level, MTRandomCompat $random, $chunkX, $chunkZ, $seed32){
                $this->level = $level;
                $this->random = $random;
                $this->baseX = $chunkX << 4;
                $this->baseZ = $chunkZ << 4;

                /*
                 * The biome that drives the decoration - BlockSource::
                 * getBiome(LevelChunk::getMax()) = the chunk's max corner.
                 */
                $this->biomeId = $this->biomeSource->getBiome($this->baseX + 16, $this->baseZ + 16);
                $biome = Biome::getBiome($this->biomeId);
                $this->baseBiomeId = $this->biomeId;
                if($biome !== null and $biome->getBaseId() !== -1){
                        $this->baseBiomeId = $biome->getBaseId();
                }

                $profile = $this->profile($this->baseBiomeId);

                /*
                 * the per-biome decorate() overrides run FIRST (they change
                 * the decorator fields), then the common BiomeDecorator::
                 * decorate loop.
                 */
                $this->biomeDecorate($profile);

                /* the common BiomeDecorator::decorate - addr 0x00599620 */
                $this->decorateLoop($profile);

                /*
                 * FoliageColor::buildGrassColor(chunkMin, chunkMin+16, ...) -
                 * the per-column biome colour blend, at the very end of
                 * BiomeDecorator::decorate (it consumes the last 256 draws).
                 */
                $this->buildGrassColors($chunkX, $chunkZ);
        }

        /* ------------------------------------------------------------------
         * per-biome profiles (the biome subclass constructors)
         * ----------------------------------------------------------------*/

        /**
         * BiomeDecorator defaults + the per-biome constructor values,
         * reconstructed from the biome ctors of libminecraftpe.so.
         *
         * @param int $biomeId
         *
         * @return int[]|float[]
         */
        private function profile($biomeId){
                if(self::$profiles === null){
                        /* the BiomeDecorator() base defaults */
                        $base = [
                                self::F_SAND => 3,
                                self::F_CLAY => 1,
                                self::F_GRAVEL => 1,
                                self::F_HUGE_MUSH => 0,
                                self::F_TREES => 0.0,   // rivers/beaches/oceans get 0-2 trees!
                                self::F_FLOWERS => 2,
                                self::F_GRASS => 1,
                                self::F_DEAD_BUSH => 0,
                                self::F_MUSHROOMS => 0,
                                self::F_REEDS => 0,
                                self::F_CACTUS => 0,
                                self::F_SPRINGS => 1,
                        ];

                        $p = [];

                        $p[Biome::PLAINS] = [self::F_TREES => 0.05, self::F_FLOWERS => 4, self::F_GRASS => 10];
                        $p[Biome::DESERT] = [self::F_TREES => -999.0, self::F_REEDS => 50, self::F_DEAD_BUSH => 2, self::F_CACTUS => 10];
                        $p[Biome::DESERT_HILLS] = $p[Biome::DESERT];
                        $p[Biome::MOUNTAINS] = [self::F_TREES => 3.0];  // + emerald ore in the override
                        $p[Biome::SMALL_MOUNTAINS] = $p[Biome::MOUNTAINS];
                        $p[Biome::FOREST] = [self::F_TREES => 10.0, self::F_GRASS => 0];
                        $p[Biome::FOREST_HILLS] = $p[Biome::FOREST];
                        $p[Biome::BIRCH_FOREST] = $p[Biome::FOREST];    // ForestBiome(2)
                        $p[Biome::BIRCH_FOREST_HILLS] = $p[Biome::FOREST];
                        $p[Biome::ROOFED_FOREST] = [self::F_TREES => -999.0, self::F_GRASS => 0]; // ForestBiome(3): the 9-cell tree grid in the override
                        $p[Biome::FLOWER_FOREST] = [self::F_TREES => 1.0, self::F_FLOWERS => 100, self::F_GRASS => 1]; // ForestBiome(1)
                        $p[Biome::TAIGA] = [self::F_TREES => 10.0, self::F_GRASS => 1, self::F_MUSHROOMS => 1];
                        $p[Biome::TAIGA_HILLS] = $p[Biome::TAIGA];
                        $p[Biome::COLD_TAIGA] = $p[Biome::TAIGA];
                        $p[Biome::COLD_TAIGA_HILLS] = $p[Biome::TAIGA];
                        $p[Biome::MEGA_TAIGA] = [self::F_TREES => 10.0, self::F_GRASS => 7, self::F_DEAD_BUSH => 1, self::F_MUSHROOMS => 3];
                        $p[Biome::MEGA_TAIGA_HILLS] = $p[Biome::MEGA_TAIGA];
                        $p[Biome::SWAMP] = [
                                self::F_TREES => 2.0, self::F_FLOWERS => 1, self::F_GRASS => 5,
                                self::F_DEAD_BUSH => 1, self::F_MUSHROOMS => 8, self::F_REEDS => 10,
                                self::F_CLAY => 1, self::F_SAND => 0, self::F_GRAVEL => 0,
                        ];
                        $p[Biome::ICE_PLAINS] = [self::F_TREES => 0.01];
                        $p[Biome::ICE_MOUNTAINS] = $p[Biome::ICE_PLAINS];
                        $p[Biome::ICE_PLAINS_SPIKES] = $p[Biome::ICE_PLAINS];
                        $p[Biome::JUNGLE] = [self::F_TREES => 25.0, self::F_GRASS => 25];
                        $p[Biome::JUNGLE_HILLS] = [self::F_TREES => 2.0, self::F_GRASS => 25];
                        $p[Biome::JUNGLE_EDGE] = [self::F_TREES => 2.0, self::F_GRASS => 25];
                        /*
                         * MutatedSavannaBiome's ctor writes into the decorator
                         * SHARED with the plain savanna (mutated biomes reuse
                         * their base's BiomeDecorator instance in 0.14.3), so
                         * the final values both decorate with are trees 2.0,
                         * flowers 2, grass 5.
                         */
                        $p[Biome::SAVANNA] = [self::F_TREES => 2.0, self::F_FLOWERS => 2, self::F_GRASS => 5];
                        $p[Biome::SAVANNA_PLATEAU] = $p[Biome::SAVANNA];
                        $p[Biome::MESA] = [self::F_TREES => -999.0, self::F_DEAD_BUSH => 20];
                        $p[Biome::MESA_PLATEAU] = $p[Biome::MESA];
                        $p[Biome::MESA_PLATEAU_F] = [self::F_TREES => 5.0, self::F_DEAD_BUSH => 20];
                        $p[Biome::MUSHROOM_ISLAND] = [self::F_TREES => -100.0, self::F_FLOWERS => -100, self::F_GRASS => -100, self::F_HUGE_MUSH => 1];
                        $p[Biome::MUSHROOM_ISLAND_SHORE] = $p[Biome::MUSHROOM_ISLAND];
                        $p[Biome::STONE_BEACH] = [self::F_TREES => -999.0];

                        self::$profiles = [$base, $p];
                }

                list($base, $p) = self::$profiles;
                if(isset($p[$biomeId])){
                        return $p[$biomeId] + $base;
                }
                return $base;
        }

        /* ------------------------------------------------------------------
         * the per-biome decorate() overrides
         * ----------------------------------------------------------------*/

        /**
         * BiomeX::decorate - the subclass overrides that run before the
         * common loop (they only adjust the profile counts + place the
         * biome-specific extras).
         *
         * @param array $profile (modified in place)
         */
        private function biomeDecorate(array &$profile){
                /* the per-biome decorate() overrides, one Populator class
                 * per vanilla Biome subclass (see populator/Populator.php) */
                $populator = $this->newBiomePopulator($this->baseBiomeId);
                if($populator !== null){
                        $populator->decorate($this, $profile);
                }
        }

        /**
         * The biome-specific steps that run AFTER the common loop (their
         * draws must come after the buildGrassColor draws in vanilla - e.g.
         * the desert well and the extreme-hills emerald ore).
         */
        private function postBiomeDecorate(){
                /* the AFTER-the-loop biome tails (desert well / emerald
                 * ore + silverfish) - their draws follow the
                 * buildGrassColor pass in vanilla */
                $populator = $this->newBiomePopulator($this->baseBiomeId);
                if($populator !== null and method_exists($populator, "postPopulate")){
                        $populator->postPopulate($this);
                }
        }

        /**
         * The biome -> Populator map (populator/*.php).
         *
         * @param int $baseBiomeId
         *
         * @return \pocketmine\level\generator\mcpe\populator\Populator|null
         */
        private function newBiomePopulator($baseBiomeId){
                switch($baseBiomeId){
                        case Biome::PLAINS:
                                return new PlainsPopulator();
                        case Biome::FOREST:
                                return new ForestPopulator();
                        case Biome::TAIGA:
                                return new TaigaPopulator();
                        case Biome::JUNGLE:
                                return new JunglePopulator();
                        case Biome::SAVANNA:
                                return new SavannaPopulator();
                        case Biome::ICE_PLAINS:
                                return new IcePopulator();
                        case Biome::DESERT:
                                return new DesertPopulator();
                        case Biome::MOUNTAINS:
                                return new ExtremeHillsPopulator();
                }
                return null;
        }

        /* ------------------------------------------------------------------
         * BiomeDecorator::decorate - the common loop - addr 0x00599620
         * ----------------------------------------------------------------*/

        /**
         * @param array $profile
         */
        private function decorateLoop(array $profile){
                $random = $this->random;

                /* 1. the ore table first (BiomeDecorator::decorateOres is the
                 *    decorator's virtual slot 0, called at the top of decorate) */
                $this->decorateOres();

                /* 2. sand patches (SandFeature(sand, 7), count 0xec) */
                for($i = 0; $i < $profile[self::F_SAND]; ++$i){
                        $x = $this->baseX + ($random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                        $y = $this->topSolidBlock($x, $z);
                        $this->placeSandPatch($x, $y, $z, Block::SAND, 7);
                }

                /* 3. clay patches (ClayFeature(4), count 0xf0) */
                for($i = 0; $i < $profile[self::F_CLAY]; ++$i){
                        $x = $this->baseX + ($random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                        $y = $this->topSolidBlock($x, $z);
                        $this->placeClayPatch($x, $y, $z);
                }

                /* 4. gravel patches (SandFeature(gravel, 6), count 0xe8) */
                for($i = 0; $i < $profile[self::F_GRAVEL]; ++$i){
                        $x = $this->baseX + ($random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                        $y = $this->topSolidBlock($x, $z);
                        $this->placeSandPatch($x, $y, $z, Block::GRAVEL, 6);
                }

                /* 5. trees - the treesPerChunk block (0xcc, a float).
                 * The vanilla gate is treesPerChunk > 0.0 - chunks with
                 * 0.0 (oceans/rivers/beaches, the BiomeDecorator ctor
                 * default) skip the whole block INCLUDING the rand%10
                 * draw. */
                $treesPerChunk = (float) $profile[self::F_TREES];
                $grassCount = $profile[self::F_GRASS];
                if($treesPerChunk > 0.0){
                        if($random->genrandInt32() % 10 === 0){
                                /* the rare branch: treeCount = randFloat *
                                 * treesPerChunk, and the grass count becomes
                                 * what the plains biome would have set */
                                $randF = F32::f32(F32::i2f($random->genrandInt32() & 0xFFFFFFFF) * 2.3283064365386963e-10);
                                $grassCount = $this->plainsGrassPerChunk();
                                $treeCount = (int) F32::f32($randF * $treesPerChunk);
                        }else{
                                $treeCount = (int) $treesPerChunk + max(0, $random->genrandInt32() % 10 - 7);
                        }

                        for($i = 0; $i < $treeCount; ++$i){
                                /* biome->createTree (the tree feature draws
                                 * happen inside getTreeFeature) */
                                $tree = $this->getTreeFeature();
                                if($tree !== null){
                                        /* _getRandomTreePosition: x = pos.x+1+rand%14 */
                                        $x = $this->baseX + 1 + ($random->genrandInt32() % 14);
                                        $z = $this->baseZ + 1 + ($random->genrandInt32() % 14);
                                        $y = $this->heightAt($x, $z);
                                        $this->placeTree($tree, $x, $y, $z);

                                        /* the TallGrassFeature(tallgrass, 1)
                                         * .place(23, 3) patch after every
                                         * tree runs when the decorate flag
                                         * is 0 - the INFINITE worlds (the
                                         * old/finite worlds pass flag 1
                                         * and skip it). */
                                        if(!$this->legacyDecorate){
                                                $this->placeTallGrassPatch($x, $y, $z, 23, 3);
                                        }
                                }
                        }
                }

                /* 6. huge mushrooms (0xf4) */
                for($i = 0; $i < $profile[self::F_HUGE_MUSH]; ++$i){
                        $x = $this->baseX + ($random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                        $y = $this->topSolidBlock($x, $z);
                        $this->placeHugeMushroom($x, $y, $z);
                }

                /* 7. flowers (0xd0, the material!=air retry loop).
                 * The vanilla loop places one flower per attempt slot
                 * until the count is used up - NOT just a single flower:
                 * the inner while retries while the target is air, and
                 * each non-air target places + continues the do-while
                 * (so flower forests really get their ~100 flowers). */
                $flowerAttempts = $profile[self::F_FLOWERS];
                if($flowerAttempts > 0){
                        $attempt = 0;
                        while($attempt < $flowerAttempts){
                                $x = $this->baseX + ($random->genrandInt32() & 0xF);
                                $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                                $h = $this->heightAt($x, $z);
                                $span = $h + 32;
                                $y = $span !== 0 ? $random->genrandInt32() % $span : 0;
                                ++$attempt;
                                list($fId, $fData) = $this->getFlowerType($x, $z);
                                if($this->level->getBlockIdAt($x, $y, $z) !== Block::AIR){
                                        $this->placeFlower($x, $y, $z, $fId, $fData);
                                }
                        }
                }

                /* 8. tall grass (the grass count, biome->getGrassFeature) */
                if($grassCount > 0){
                        for($i = 0; $i < $grassCount; ++$i){
                                $dx = $random->genrandInt32() & 0xF;
                                $dz = $random->genrandInt32() & 0xF;
                                $y = $this->getRandomHeight($dx, $dz);
                                $type = $this->getGrassFeatureType();
                                $this->placeTallGrass($this->baseX + $dx, $y, $this->baseZ + $dz, $type);
                        }
                }

                /* 9. dead bushes (0xd8) */
                for($i = 0; $i < $profile[self::F_DEAD_BUSH]; ++$i){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeDeadBush($this->baseX + $dx, $y, $this->baseZ + $dz);
                }

                /* 10. water lilies (0xc8) - never non-zero in 0.14.3 */

                /* 11. mushrooms (0xdc) - the exact 25%/12.5% retry
                 * structure of the original:
                 *   - 25% (rand & 3 == 0): a BROWN mushroom at the column
                 *     top, then 12.5% (rand & 7 == 0) an extra RED one at a
                 *     random height
                 *   - else 12.5% (rand & 7 == 0): a RED mushroom at a
                 *     random height, else nothing this attempt
                 */
                for($i = 0; $i < $profile[self::F_MUSHROOMS]; ++$i){
                        if(($random->genrandInt32() & 3) === 0){
                                $dx = $random->genrandInt32() & 0xF;
                                $dz = $random->genrandInt32() & 0xF;
                                $y = $this->topSolidBlock($this->baseX + $dx, $this->baseZ + $dz);
                                $this->placeSmallMushroom($this->baseX + $dx, $y, $this->baseZ + $dz, false);

                                if(($random->genrandInt32() & 7) === 0){
                                        $dx = $random->genrandInt32() & 0xF;
                                        $dz = $random->genrandInt32() & 0xF;
                                        $y = $this->getRandomHeight($dx, $dz);
                                        $this->placeSmallMushroom($this->baseX + $dx, $y, $this->baseZ + $dz, true);
                                }
                        }elseif(($random->genrandInt32() & 7) === 0){
                                $dx = $random->genrandInt32() & 0xF;
                                $dz = $random->genrandInt32() & 0xF;
                                $y = $this->getRandomHeight($dx, $dz);
                                $this->placeSmallMushroom($this->baseX + $dx, $y, $this->baseZ + $dz, true);
                        }
                }
                /* after the loop: 25% brown / 12.5% red at a random height */
                if(($random->genrandInt32() & 3) === 0){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeSmallMushroom($this->baseX + $dx, $y, $this->baseZ + $dz, false);
                }
                if(($random->genrandInt32() & 7) === 0){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeSmallMushroom($this->baseX + $dx, $y, $this->baseZ + $dz, true);
                }

                /* 12. sugar cane (0xe0, plus the always-10 extra pass) */
                for($i = 0; $i < $profile[self::F_REEDS]; ++$i){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeReeds($this->baseX + $dx, $y, $this->baseZ + $dz);
                }
                for($i = 0; $i < 10; ++$i){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeReeds($this->baseX + $dx, $y, $this->baseZ + $dz);
                }

                /* 13. pumpkins - 1-in-32 chunks, at a random surface pos */
                if(($random->genrandInt32() & 0x1F) === 0){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->topSolidBlock($this->baseX + $dx, $this->baseZ + $dz);
                        $this->placePumpkin($this->baseX + $dx, $y, $this->baseZ + $dz);
                }

                /* 14. cacti (0xe4) */
                for($i = 0; $i < $profile[self::F_CACTUS]; ++$i){
                        $dx = $random->genrandInt32() & 0xF;
                        $dz = $random->genrandInt32() & 0xF;
                        $y = $this->getRandomHeight($dx, $dz);
                        $this->placeCactus($this->baseX + $dx, $y, $this->baseZ + $dz);
                }

                /* 15. water/lava springs (the 0xf8 gate - the spawn-distance
                 * gate never fires in infinite worlds because postProcess
                 * passes FLT_MAX, so no draw is consumed here).
                 * The exact vanilla draw orders:
                 *   water: x, span, ynum, z  - y = ynum % (span % 120 + 8)
                 *   lava:  x, span1, ynum1, ynum2, z -
                 *          y = ynum2 % ((ynum1 % (span1 % 112 + 8)) + 8)
                 * (lava is double-nested, which biases it toward the
                 * depths).  The placement itself is the SpringFeature
                 * port: buried in stone with exactly one open side. */
                if($profile[self::F_SPRINGS] !== 0){
                        $water = new SpringFeature(Block::WATER);
                        for($i = 0; $i < 50; ++$i){
                                $x = $this->baseX + ($random->genrandInt32() & 0xF);
                                $span = $random->genrandInt32();
                                $yNum = $random->genrandInt32();
                                $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                                $y = $yNum % (($span % 120) + 8);
                                $water->place($this->level, $random, $x, $y, $z);
                        }
                        $lava = new SpringFeature(Block::LAVA);
                        for($i = 0; $i < 20; ++$i){
                                $x = $this->baseX + ($random->genrandInt32() & 0xF);
                                $span1 = $random->genrandInt32();
                                $yNum1 = $random->genrandInt32();
                                $yNum2 = $random->genrandInt32();
                                $z = $this->baseZ + ($random->genrandInt32() & 0xF);
                                $inner = $yNum1 % (($span1 % 112) + 8);
                                $y = $yNum2 % ($inner + 8);
                                $lava->place($this->level, $random, $x, $y, $z);
                        }
                }

                /* 16. buildGrassColor runs in populate() (writes the colors) */

                /* the post-loop biome extras (desert well / emerald ore) -
                 * AFTER the color pass in vanilla we keep the draw order by
                 * placing them after the colors are computed in populate() */
        }

        /* ------------------------------------------------------------------
         * BiomeDecorator::decorateOres - addr 0x0059bef0 (+ mesa gold)
         * ----------------------------------------------------------------*/

        /** @var array|null [blockId, blockData, veinSize, count, minY, maxY, depthAverage] */
        private static $oreTable = null;

        private function decorateOres(){
                if(self::$oreTable === null){
                        self::$oreTable = [
                                [Block::DIRT, 0, 33, 10, 0, 128, false],
                                [Block::GRAVEL, 0, 33, 8, 0, 128, false],
                                [Block::STONE, 3, 33, 10, 0, 80, false],   // diorite
                                [Block::STONE, 1, 33, 10, 0, 80, false],   // granite
                                [Block::STONE, 5, 33, 10, 0, 80, false],   // andesite
                                [Block::COAL_ORE, 0, 17, 20, 0, 128, false],
                                [Block::IRON_ORE, 0, 9, 20, 0, 64, false],
                                [Block::GOLD_ORE, 0, 9, 2, 0, 32, false],
                                [Block::REDSTONE_ORE, 0, 8, 8, 0, 16, false],
                                [Block::DIAMOND_ORE, 0, 8, 1, 0, 16, false],
                                [Block::LAPIS_ORE, 0, 7, 1, 16, 16, true],
                        ];
                }

                /* the 1-in-16 extra gravel pass (drawn first) */
                $extraGravel = ($this->random->genrandInt32() & 0xF) === 0;

                foreach(self::$oreTable as $i => $ore){
                        list($id, $data, $size, $count, $minY, $maxY, $depthAverage) = $ore;

                        if($depthAverage){
                                /* lapis: y = nextInt(16) + nextInt(16) + 16 - 16 */
                                for($v = 0; $v < $count; ++$v){
                                        $y = $this->random->genrandInt32() % $minY + $this->random->genrandInt32() % $minY + $minY - $minY;
                                        $this->placeOreVein($id, $data, $size, $y);
                                }
                                continue;
                        }

                        $this->placeOreVeins($id, $data, $size, $count, $minY, $maxY);

                        if($extraGravel and $id === Block::GRAVEL){
                                $this->placeOreVeins($id, $data, $size, 80, 0, 50);
                        }
                }

                /* MesaBiome::Decorator::decorateOres - 20 gold veins @ 32-80 */
                if($this->baseBiomeId === Biome::MESA or $this->baseBiomeId === Biome::MESA_PLATEAU_F
                                or $this->baseBiomeId === Biome::MESA_PLATEAU){
                        $this->placeOreVeins(Block::GOLD_ORE, 0, 8, 20, 32, 80);
                }
        }

        /**
         * decorateDepthSpan - addr 0x0059b954 (3 draws per vein: x, y, z).
         *
         * @param int $id
         * @param int $data
         * @param int $size
         * @param int $count
         * @param int $minY
         * @param int $maxY
         */
        private function placeOreVeins($id, $data, $size, $count, $minY, $maxY){
                $span = $maxY - $minY;
                for($i = 0; $i < $count; ++$i){
                        $x = $this->baseX + ($this->random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($this->random->genrandInt32() & 0xF);
                        $y = $span !== 0 ? $minY + ($this->random->genrandInt32() % $span) : $minY;
                        $this->placeOreVein($id, $data, $size, $y, $x, $z);
                }
        }

        /**
         * OreFeature::place - addr 0x005ef27c-ish (WorldGenMinable's
         * ellipsoid walk; three draws: the angle + the two y offsets).
         */
        private function placeOreVein($id, $data, $size, $y, $x = null, $z = null){
                if($y < 1 or $y > 120){
                        return;
                }
                if($x === null){
                        $x = $this->baseX + ($this->random->genrandInt32() & 0xF);
                        $z = $this->baseZ + ($this->random->genrandInt32() & 0xF);
                }
                if($size === 0){
                        return;
                }

                $random = $this->random;

                /* float f = rand.nextFloat() * PI */
                $f = F32::f32(F32::f32(F32::i2f($random->genrandInt32()) * 2.3283064365386963e-10) * M_PI);
                $fSin = sin($f);
                $fCos = cos($f);

                $x1 = $x + 8 + $fSin * $size / 8.0;
                $x2 = $x + 8 - $fSin * $size / 8.0;
                $z1 = $z + 8 + $fCos * $size / 8.0;
                $z2 = $z + 8 - $fCos * $size / 8.0;
                $y1 = $y + ($random->genrandInt32() % 3) - 2;
                $y2 = $y + ($random->genrandInt32() % 3) - 2;

                $xMin = (int) round($x1);
                $xMax = (int) round($x2);
                $zMin = (int) round($z1);
                $zMax = (int) round($z2);
                $yMin = max(1, min($y1, $y2));
                $yMax = min(126, max($y1, $y2));
                if($yMin > $yMax){
                        return;
                }

                $xLo = min($xMin, $xMax); $xHi = max($xMin, $xMax);
                $zLo = min($zMin, $zMax); $zHi = max($zMin, $zMax);

                for($bx = $xLo; $bx <= $xHi; ++$bx){
                        $tx = ($x2 != $x1) ? ($bx - $x1) / ($x2 - $x1) : 0.0;
                        for($by = $yMin; $by <= $yMax; ++$by){
                                $ty = ($y2 != $y1) ? ($by - $y1) / ($y2 - $y1) : 0.0;
                                for($bz = $zLo; $bz <= $zHi; ++$bz){
                                        $tz = ($z2 != $z1) ? ($bz - $z1) / ($z2 - $z1) : 0.0;
                                        if($tx * $tx + $ty * $ty + $tz * $tz <= 1.0){
                                                if($this->level->getBlockIdAt($bx, $by, $bz) === Block::STONE){
                                                        $this->level->setBlockIdAt($bx, $by, $bz, $id);
                                                        $this->level->setBlockDataAt($bx, $by, $bz, $data);
                                                }
                                        }
                                }
                        }
                }
        }

        /* ==================================================================
         * position helpers
         * ==================================================================*/

        /**
         * BlockSource::getHeightmap - the first free y above the terrain.
         *
         * @param int $x
         * @param int $z
         *
         * @return int
         */
        public function heightAt($x, $z){
                for($y = 127; $y > 0; --$y){
                        if($this->level->getBlockIdAt($x, $y, $z) !== Block::AIR){
                                return $y + 1;
                        }
                }
                return 1;
        }

        /**
         * BlockSource::getTopSolidBlock(x, z, false) - the topmost
         * non-air block (water counts, like the original's liquid scan).
         *
         * @param int $x
         * @param int $z
         *
         * @return int
         */
        public function topSolidBlock($x, $z){
                for($y = 127; $y > 0; --$y){
                        $id = $this->level->getBlockIdAt($x, $y, $z);
                        if($id !== Block::AIR){
                                return $y;
                        }
                }
                return 1;
        }

        /**
         * BiomeDecorator::_getRandomHeight - addr 0x00598d38:
         * y = rand % (heightmap(x, z) * 2), 0 when the heightmap is 0.
         *
         * @param int $dx chunk-relative x
         * @param int $dz chunk-relative z
         *
         * @return int
         */
        private function getRandomHeight($dx, $dz){
                $h = $this->heightAt($this->baseX + $dx, $this->baseZ + $dz);
                if($h * 2 === 0){
                        return 0;
                }
                return $this->random->genrandInt32() % ($h * 2);
        }

        /**
         * What the plains biome would have set its grass count to for this
         * chunk (PlainsBiome::decorate reads the plains biome's own value
         * in the rare tree branch).
         *
         * @return int
         */
        private function plainsGrassPerChunk(){
                $n = FoliageColor::biomeNoise()->getValue2D(
                        F32::i2f($this->baseX + 8), F32::i2f($this->baseZ + 8));
                return $n < -0.8 ? 5 : 10;
        }

        /**
         * @param int $biomeId
         *
         * @return bool
         */
        public function isSubtype($biomeId){
                return $this->baseBiomeId === $biomeId;
        }

        /**
         * @return bool
         */
        public function isBirch(){
                return $this->baseBiomeId === Biome::BIRCH_FOREST
                        or $this->baseBiomeId === Biome::BIRCH_FOREST_HILLS
                        or $this->biomeId === Biome::BIRCH_FOREST_M
                        or $this->biomeId === Biome::BIRCH_FOREST_HILLS_M;
        }

        /**
         * @return bool
         */
        public function isMegaTaiga(){
                return $this->baseBiomeId === Biome::MEGA_TAIGA
                        or $this->baseBiomeId === Biome::MEGA_TAIGA_HILLS
                        or $this->biomeId === Biome::MEGA_TAIGA_M
                        or $this->biomeId === Biome::MEGA_TAIGA_HILLS_M;
        }

        /* ==================================================================
         * tree features - Biome::getTreeFeature per subclass
         * ==================================================================*/

        const TREE_OAK = 0;         // TreeFeature (0x6c)
        const TREE_FANCY = 1;        // FancyTreeFeature (0x94)
        const TREE_BIRCH = 2;        // BirchFeature (0x74)
        const TREE_SPRUCE = 3;       // SpruceFeature (0x70)
        const TREE_PINE = 4;         // PineFeature (0x80)
        const TREE_MEGA_PINE = 5;    // MegaPineTreeFeature (0x84)
        const TREE_MEGA_PINE_TALL = 6; // MegaPineTreeFeature tall (0x88)
        const TREE_SWAMP = 7;        // SwampTreeFeature (0x9c)
        const TREE_JUNGLE = 8;       // JungleTreeFeature (0xac)
        const TREE_JUNGLE_BUSH = 9;  // GroundBushFeature (0xa8)
        const TREE_MEGA_JUNGLE = 10; // MegaJungleTreeFeature (0xb0)
        const TREE_SAVANNA = 11;     // SavannaTreeFeature (0xbc)
        const TREE_ROOF = 12;        // RoofTreeFeature (0x78)
        const TREE_BIRCH_TALL = 13;  // BirchFeature(0,1) - the tall birch (0xc0)
        const TREE_NONE = -1;

        /**
         * biome->createTree - the per-biome getTreeFeature overrides.
         * Returns null when the biome has no tree this roll (the draw
         * still happened).
         *
         * @return int|null
         */
        public function getTreeFeature(){
                $random = $this->random;
                switch($this->baseBiomeId){
                        case Biome::PLAINS:
                                /* PlainsBiome::getTreeFeature: 1-in-3 no tree */
                                if($random->genrandInt32() % 3 === 0){
                                        return null;
                                }
                                return self::TREE_OAK;

                        case Biome::FOREST:
                                /* ForestBiome::getTreeFeature */
                                if($this->biomeId === Biome::ROOFED_FOREST or $this->biomeId === Biome::ROOFED_FOREST_M){
                                        if($random->genrandInt32() % 3 === 0){
                                                return self::TREE_BIRCH;
                                        }
                                        return self::TREE_ROOF;
                                }
                                if($this->biomeId === Biome::FLOWER_FOREST){
                                        if($random->genrandInt32() % 3 === 0){
                                                return self::TREE_BIRCH;
                                        }
                                }
                                if($random->genrandInt32() % 5 === 0){
                                        return self::TREE_BIRCH;
                                }
                                if($random->genrandInt32() % 10 === 0){
                                        return self::TREE_FANCY;
                                }
                                return self::TREE_OAK;

                        case Biome::BIRCH_FOREST:
                        case Biome::BIRCH_FOREST_HILLS:
                                if($random->genrandInt32() % 5 === 0){
                                        return self::TREE_OAK;
                                }
                                return self::TREE_BIRCH;

                        case Biome::TAIGA:
                                /* TaigaBiome::getTreeFeature */
                                if($this->isMegaTaiga()){
                                        $r = $random->genrandInt32();
                                        if($r % 3 !== 0){
                                                return ($random->genrandInt32() % 3 === 0) ? self::TREE_PINE : self::TREE_SPRUCE;
                                        }
                                        if($this->baseBiomeId === Biome::MEGA_TAIGA_HILLS){
                                                return self::TREE_MEGA_PINE_TALL;
                                        }
                                        if($random->genrandInt32() % 13 !== 0){
                                                return self::TREE_MEGA_PINE;
                                        }
                                        return self::TREE_MEGA_PINE_TALL;
                                }
                                return ($random->genrandInt32() % 3 === 0) ? self::TREE_PINE : self::TREE_SPRUCE;

                        case Biome::ICE_PLAINS:
                                /* IceBiome::getTreeFeature: always spruce */
                                return self::TREE_SPRUCE;

                        case Biome::MOUNTAINS:
                                /* ExtremeHillsBiome::getTreeFeature */
                                if($random->genrandInt32() % 3 !== 0){
                                        return self::TREE_SPRUCE;
                                }
                                if($random->genrandInt32() % 10 === 0){
                                        return self::TREE_FANCY;
                                }
                                return self::TREE_OAK;

                        case Biome::JUNGLE:
                                /* JungleBiome::getTreeFeature */
                                if($random->genrandInt32() % 10 === 0){
                                        return self::TREE_FANCY;
                                }
                                if(($random->genrandInt32() & 1) !== 0){
                                        if($this->baseBiomeId === Biome::JUNGLE and $random->genrandInt32() % 10 === 0){
                                                return self::TREE_MEGA_JUNGLE;
                                        }
                                        return self::TREE_JUNGLE;
                                }
                                return self::TREE_JUNGLE_BUSH;

                        case Biome::SAVANNA:
                                /* SavannaBiome::getTreeFeature: 1-in-5 a tree */
                                if($random->genrandInt32() % 5 === 0){
                                        return self::TREE_SAVANNA;
                                }
                                return null;

                        case Biome::SWAMP:
                                /* SwampBiome::getTreeFeature: 1-in-20 a huge
                                 * mushroom, else the swamp oak */
                                if($random->genrandInt32() % 20 === 0){
                                        return self::TREE_NONE; // huge mushroom handled in placeTree
                                }
                                return self::TREE_SWAMP;

                        case Biome::MESA_PLATEAU_F:
                                /* MesaBiome::getTreeFeature: the base oak */
                                return self::TREE_OAK;

                        default:
                                /* Biome::getTreeFeature: 10% fancy, else oak */
                                if($random->genrandInt32() % 10 === 0){
                                        return self::TREE_FANCY;
                                }
                                return self::TREE_OAK;
                }
        }

        /**
         * BiomeDecorator::_placeFeature for trees - dispatches to the
         * faithful Feature ports in generator/mcpe/object/ (one file
         * per vanilla tree class; the old inline approximation was
         * replaced wholesale, so the draw streams are the vanilla ones).
         *
         * @param int|null $type TREE_* constant (null = skip)
         * @param int $x
         * @param int $y position ON TOP of the ground
         * @param int $z
         */
        public function placeTree($type, $x, $y, $z){
                if($type === null){
                        return;
                }
                if($type === self::TREE_NONE){
                        /* the swamp biome's 1-in-20 "huge mushroom" tree roll */
                        $mush = new HugeMushroomFeature();
                        $mush->place($this->level, $this->random, $x, $y, $z);
                        return;
                }

                $tree = $this->newTreeFeature($type);
                if($tree !== null){
                        $tree->place($this->level, $this->random, $x, $y, $z);
                }
        }

        /**
         * The BiomeDecorator ctor feature slots (this+0x6c .. this+0xc0)
         * as Feature instances.
         *
         * @param int $type
         *
         * @return object|null
         */
        private function newTreeFeature($type){
                switch($type){
                        case self::TREE_OAK:
                                return new TreeFeature();                  /* slot 0x6c: TreeFeature(0,0,0,0) */
                        case self::TREE_FANCY:
                                return new FancyTreeFeature();             /* slot 0x94 */
                        case self::TREE_BIRCH:
                                return new BirchFeature(false, false);     /* slot 0x74 */
                        case self::TREE_SPRUCE:
                                return new SpruceFeature();                /* slot 0x70 */
                        case self::TREE_PINE:
                                return new PineFeature();                  /* slot 0x80 */
                        case self::TREE_MEGA_PINE:
                                return new MegaPineTreeFeature(false, false);  /* slot 0x84 */
                        case self::TREE_MEGA_PINE_TALL:
                                return new MegaPineTreeFeature(false, true);   /* slot 0x88 */
                        case self::TREE_SWAMP:
                                return new SwampTreeFeature();             /* slot 0x9c */
                        case self::TREE_JUNGLE:
                                return new JungleTreeFeature();            /* slot 0xac */
                        case self::TREE_JUNGLE_BUSH:
                                return new GroundBushFeature();            /* slot 0xa8: (3,3) */
                        case self::TREE_MEGA_JUNGLE:
                                return new MegaJungleTreeFeature(false, 10, 0x14, 3, 3);  /* slot 0xb0 */
                        case self::TREE_SAVANNA:
                                return new SavannaTreeFeature();           /* slot 0xbc */
                        case self::TREE_ROOF:
                                return new RoofTreeFeature();              /* slot 0x78 */
                        case self::TREE_BIRCH_TALL:
                                return new BirchFeature(false, true);      /* slot 0xc0: BirchFeature(0,1) */
                }
                return null;
        }

        /* ==================================================================
         * plant features
         * ==================================================================*/

        /**
         * biome->getGrassFeature - tall grass (0x8c, data 1) or a fern
         * (0x90, data 2).
         *
         * @return int the tall grass block data (1 = grass, 2 = fern)
         */
        private function getGrassFeatureType(){
                switch($this->baseBiomeId){
                        case Biome::TAIGA:
                                return ($this->random->genrandInt32() % 5 === 0) ? 2 : 1;
                        case Biome::JUNGLE:
                                return (($this->random->genrandInt32() & 3) === 0) ? 2 : 1;
                        default:
                                return 1;   // Biome::getGrassFeature: no draw
                }
        }

        /**
         * TallGrassFeature::place(BlockSource&, BlockPos const&, Random&)
         * (the 3-arg default = 128 attempts, spread 4 - the desktop
         * WorldGenTallGrass generate).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $data 1 = grass, 2 = fern
         */
        private function placeTallGrass($x, $y, $z, $data){
                $this->placeTallGrassAt($x, $y, $z, $data, 128, 4);
        }

        /**
         * TallGrassFeature::place(source, pos, random, num, spread) -
         * addr 0x005ef21c. num placement attempts; each jittered
         * dx = rand%spread - rand%spread, dy = (rand&3) - (rand&3),
         * dz = rand%spread - rand%spread (6 draws per attempt), placed
         * only on air with a grass/dirt block below.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $num
         * @param int $spread
         */
        public function placeTallGrassPatch($x, $y, $z, $num, $spread){
                $this->placeTallGrassAt($x, $y, $z, 1, $num, $spread);
        }

        private function placeTallGrassAt($x, $y, $z, $data, $num, $spread){
                $random = $this->random;
                $level = $this->level;

                /* walk down to the ground first */
                $cy = $y;
                while($cy > 0 and $level->getBlockIdAt($x, $cy, $z) === Block::AIR){
                        --$cy;
                }

                for($i = 0; $i < $num; ++$i){
                        if($spread !== 0){
                                $dx = ($random->genrandInt32() % $spread) - ($random->genrandInt32() % $spread);
                        }else{
                                $dx = 0;
                        }
                        $dy = ($random->genrandInt32() & 3) - ($random->genrandInt32() & 3);
                        if($spread !== 0){
                                $dz = ($random->genrandInt32() % $spread) - ($random->genrandInt32() % $spread);
                        }else{
                                $dz = 0;
                        }

                        $px = $x + $dx;
                        $py = $cy + $dy;
                        $pz = $z + $dz;

                        if($py >= 1 and $py < 127 and $level->getBlockIdAt($px, $py, $pz) === Block::AIR){
                                $below = $level->getBlockIdAt($px, $py - 1, $pz);
                                if($below === Block::GRASS or $below === Block::DIRT){
                                        $level->setBlockIdAt($px, $py, $pz, Block::TALL_GRASS);
                                        $level->setBlockDataAt($px, $py, $pz, $data);
                                }
                        }
                }
        }

        /**
         * biome->getRandomFlowerTypeAndData - the per-biome flower tables.
         *
         * @param int $x
         * @param int $z
         *
         * @return int[] [blockId, blockData]
         */
        private function getFlowerType($x, $z){
                $random = $this->random;

                switch($this->baseBiomeId){
                        case Biome::PLAINS:
                                /* PlainsBiome::getRandomFlowerTypeAndData -
                                 * the flower-field noise + the 1-in-3 table */
                                $n = FoliageColor::biomeNoise()->getValue2D(
                                        F32::i2f($x), F32::i2f($z));
                                if($n < -0.8){
                                        $r = $random->genrandInt32() % 3;
                                        if($r === 0){
                                                return [Block::POPPY, 0];
                                        }elseif($r === 1){
                                                return [Block::DANDELION, 0];
                                        }
                                        return [Block::DANDELION, 0];
                                }
                                $r = $random->genrandInt32();
                                if($r % 3 === 0){
                                        return [Block::POPPY, 0];
                                }elseif($r % 3 === 1){
                                        return [Block::DANDELION, 0];
                                }
                                return [Block::POPPY, 0];

                        case Biome::SWAMP:
                                /* SwampBiome::getRandomFlowerTypeAndData:
                                 * blue orchids + the occasional mushroom */
                                if($random->genrandInt32() % 3 !== 0){
                                        return [Block::POPPY, 1]; /* blue orchid */
                                }
                                return [Block::POPPY, 0]; /* the swamp fallback */

                        default:
                                /* Biome::getRandomFlowerTypeAndData: the
                                 * yellow flower, no draw */
                                return [Block::DANDELION, 0];
                }
        }

        /**
         * FlowerFeature::placeFlower - addr 0x005edbc4: up to 64 jitter
         * attempts around the position (dx/dz +-7, dy +-3, 6 draws per
         * attempt), placed on air above grass/dirt.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $fId
         * @param int $fData
         */
        private function placeFlower($x, $y, $z, $fId, $fData){
                $random = $this->random;
                $level = $this->level;

                for($i = 0; $i < 64; ++$i){
                        $py = $y + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));
                        $px = $x + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));
                        $pz = $z + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));

                        if($py >= 1 and $py < 127 and $level->getBlockIdAt($px, $py, $pz) === Block::AIR){
                                $below = $level->getBlockIdAt($px, $py - 1, $pz);
                                if($below === Block::GRASS or $below === Block::DIRT){
                                        $level->setBlockIdAt($px, $py, $pz, $fId);
                                        $level->setBlockDataAt($px, $py, $pz, $fData);
                                        return true;
                                }
                        }
                }
                return false;
        }

        /**
         * DoublePlantFeature::place - addr 0x00602610-ish: the two-block
         * tall plant (sunflower/lilac/tall grass/large fern/rose/peony).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $type 0 sunflower, 1 lilac, 2 tall grass, 3 large fern, 4 rose, 5 peony
         *
         * @return bool
         */
        public function placeDoublePlant($x, $y, $z, $type){
                $level = $this->level;

                if($y < 1 or $y > 125){
                        return false;
                }

                /* walk down to the surface like the feature does */
                while($y > 0 and $level->getBlockIdAt($x, $y, $z) === Block::AIR){
                        --$y;
                }
                ++$y;

                $below = $level->getBlockIdAt($x, $y - 1, $z);
                if(($below === Block::GRASS or $below === Block::DIRT)
                                and $level->getBlockIdAt($x, $y, $z) === Block::AIR
                                and $level->getBlockIdAt($x, $y + 1, $z) === Block::AIR){
                        $level->setBlockIdAt($x, $y, $z, Block::DOUBLE_PLANT);
                        $level->setBlockDataAt($x, $y, $z, $type);
                        $level->setBlockIdAt($x, $y + 1, $z, Block::DOUBLE_PLANT);
                        $level->setBlockDataAt($x, $y + 1, $z, $type | 8);
                        return true;
                }
                return false;
        }

        /**
         * ReedsFeature::place - addr 0x00609604 (WorldGenReed): 20
         * attempts; each jittered +-3 in x/z (2 draws), placed on water-
         * adjacent grass/dirt/sand with height 2 + rand%(rand%3+1)
         * (2 draws).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        private function placeReeds($x, $y, $z){
                $random = $this->random;
                $level = $this->level;

                for($i = 0; $i < 20; ++$i){
                        $px = $x + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));
                        $pz = $z + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));

                        /* find the surface */
                        $py = $y;
                        while($py > 0 and $level->getBlockIdAt($px, $py, $pz) === Block::AIR){
                                --$py;
                        }

                        $ground = $level->getBlockIdAt($px, $py, $pz);
                        if($ground !== Block::GRASS and $ground !== Block::DIRT and $ground !== Block::SAND){
                                continue;
                        }
                        if($level->getBlockIdAt($px, $py + 1, $pz) !== Block::AIR){
                                continue;
                        }

                        /* reeds need water next to the ground block */
                        if(!self::isWaterId($level->getBlockIdAt($px + 1, $py, $pz))
                                        and !self::isWaterId($level->getBlockIdAt($px - 1, $py, $pz))
                                        and !self::isWaterId($level->getBlockIdAt($px, $py, $pz + 1))
                                        and !self::isWaterId($level->getBlockIdAt($px, $py, $pz - 1))){
                                continue;
                        }

                        $h = 2 + ($random->genrandInt32() % (($random->genrandInt32() % 3) + 1));
                        for($c = 1; $c <= $h; ++$c){
                                if($level->getBlockIdAt($px, $py + $c, $pz) !== Block::AIR){
                                        break;
                                }
                                $level->setBlockIdAt($px, $py + $c, $pz, Block::REEDS);
                        }
                        return true;
                }
                return false;
        }

        /**
         * CactusFeature::place - addr 0x005e7008: 10 attempts, each with
         * 6 draws (x/z +-7, y +-3), placed on sand, height 1 + rand%(rand%3+1)
         * (2 draws).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        private function placeCactus($x, $y, $z){
                $random = $this->random;
                $level = $this->level;

                for($i = 0; $i < 10; ++$i){
                        $py = $y + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));
                        $px = $x + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));
                        $pz = $z + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));

                        if($py < 1 or $py > 126 or $level->getBlockIdAt($px, $py, $pz) !== Block::AIR){
                                continue;
                        }
                        if($level->getBlockIdAt($px, $py - 1, $pz) !== Block::SAND and $level->getBlockIdAt($px, $py - 1, $pz) !== Block::CACTUS){
                                continue;
                        }
                        /* cacti break on neighbouring solid blocks */
                        if($level->getBlockIdAt($px + 1, $py, $pz) !== Block::AIR or $level->getBlockIdAt($px - 1, $py, $pz) !== Block::AIR
                                        or $level->getBlockIdAt($px, $py, $pz + 1) !== Block::AIR or $level->getBlockIdAt($px, $py, $pz - 1) !== Block::AIR){
                                continue;
                        }

                        $h = 1 + ($random->genrandInt32() % (($random->genrandInt32() % 3) + 1));
                        for($c = 0; $c < $h; ++$c){
                                $level->setBlockIdAt($px, $py + $c, $pz, Block::CACTUS);
                                $level->setBlockDataAt($px, $py + $c, $pz, 0);
                        }
                        return true;
                }
                return false;
        }

        /**
         * DeadBushFeature::place - addr 0x006072cc: walk down to the
         * ground, then 4 attempts (x/z +-7, y +-3, 6 draws each), placed
         * on sand/hardened clay when the position is empty.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        private function placeDeadBush($x, $y, $z){
                $random = $this->random;
                $level = $this->level;

                for($i = 0; $i < 4; ++$i){
                        $px = $x + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));
                        $py = $y + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));
                        $pz = $z + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));

                        if($py >= 1 and $py < 127 and $level->getBlockIdAt($px, $py, $pz) === Block::AIR){
                                $below = $level->getBlockIdAt($px, $py - 1, $pz);
                                if($below === Block::SAND or $below === Block::HARDENED_CLAY){
                                        $level->setBlockIdAt($px, $py, $pz, Block::DEAD_BUSH);
                                        $level->setBlockDataAt($px, $py, $pz, 0);
                                }
                        }
                }
                return true;
        }

        /**
         * The small mushroom FlowerFeatures (brown = top placement,
         * red = random-height placement).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param bool $red
         */
        private function placeSmallMushroom($x, $y, $z, $red){
                $level = $this->level;
                $id = $red ? Block::RED_MUSHROOM : Block::BROWN_MUSHROOM;

                if($y >= 1 and $y < 127 and $level->getBlockIdAt($x, $y, $z) === Block::AIR){
                        $below = $level->getBlockIdAt($x, $y - 1, $z);
                        if($below === Block::GRASS or $below === Block::DIRT or $below === Block::MYCELIUM or $below === Block::STONE){
                                $level->setBlockIdAt($x, $y, $z, $id);
                                $level->setBlockDataAt($x, $y, $z, 0);
                                return true;
                        }
                }
                return false;
        }

        /**
         * HugeMushroomFeature::place - the faithful port lives in
         * generator/mcpe/object/HugeMushroomFeature.php (2-3 draws:
         * the type roll, 4 + rand%3 height and the 1-in-12 giant
         * doubling; brown = one 7x7 cap layer, red = four layers,
         * plus the swamp shallow-water special).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        public function placeHugeMushroom($x, $y, $z){
                $mush = new HugeMushroomFeature();
                $mush->place($this->level, $this->random, $x, $y, $z);
        }

        /**
         * PumpkinFeature::place.
         */
        private function placePumpkin($x, $y, $z){
                $level = $this->level;
                if($level->getBlockIdAt($x, $y + 1, $z) === Block::AIR){
                        $below = $level->getBlockIdAt($x, $y, $z);
                        if($below === Block::GRASS or $below === Block::DIRT){
                                $level->setBlockIdAt($x, $y + 1, $z, Block::PUMPKIN);
                                $level->setBlockDataAt($x, $y + 1, $z, 0);
                                return true;
                        }
                }
                return false;
        }

        /**
         * MelonFeature::place - addr 0x005e7fd8 (64 jitter attempts).
         */
        public function placeMelon($x, $y, $z){
                $random = $this->random;
                $level = $this->level;

                for($i = 0; $i < 64; ++$i){
                        $px = $x + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));
                        $py = $y + (($random->genrandInt32() & 3) - ($random->genrandInt32() & 3));
                        $pz = $z + (($random->genrandInt32() & 7) - ($random->genrandInt32() & 7));

                        if($py >= 1 and $py < 126 and $level->getBlockIdAt($px, $py, $pz) === Block::AIR){
                                $below = $level->getBlockIdAt($px, $py - 1, $pz);
                                if($below === Block::GRASS or $below === Block::DIRT){
                                        $level->setBlockIdAt($px, $py, $pz, Block::MELON_BLOCK);
                                        $level->setBlockDataAt($px, $py, $pz, 0);
                                        return true;
                                }
                        }
                }
                return false;
        }

        /**
         * VinesFeature::place - the faithful port in
         * generator/mcpe/object/VinesFeature.php: walks the column UP
         * (jittering x/z with 4 draws per solid step) and hangs
         * vines off solid sides at empty positions.  The old inline
         * version consumed draws but never placed a vine.
         */
        public function placeVines($x, $y, $z){
                $vines = new VinesFeature();
                $vines->place($this->level, $this->random, $x, $y, $z);
        }

        /**
         * BlockBlobFeature::place - the moss-stone boulders of the mega
         * taigas (radius 3).
         */
        public function placeMossBlob($x, $y, $z){
                $level = $this->level;
                $r = 1 + ($this->random->genrandInt32() % 3);

                for($ly = $y; $ly < $y + $r; ++$ly){
                        for($lx = -$r; $lx <= $r; ++$lx){
                                for($lz = -$r; $lz <= $r; ++$lz){
                                        if($lx * $lx + ($ly - $y) * ($ly - $y) + $lz * $lz > ($r + 1) * ($r + 1)){
                                                continue;
                                        }
                                        if($level->getBlockIdAt($x + $lx, $ly, $z + $lz) === Block::AIR
                                                        or $level->getBlockIdAt($x + $lx, $ly, $z + $lz) === Block::TALL_GRASS){
                                                $level->setBlockIdAt($x + $lx, $ly, $z + $lz, Block::MOSS_STONE);
                                                $level->setBlockDataAt($x + $lx, $ly, $z + $lz, 0);
                                        }
                                }
                        }
                }
                return true;
        }

        /**
         * IceSpikeFeature::place - the packed-ice spikes of the Ice
         * Plains Spikes.
         */
        public function placeIceSpike($x, $y, $z){
                $level = $this->level;
                $h = 4 + $this->random->genrandInt32() % 8;

                for($i = 0; $i < $h; ++$i){
                        if($y + $i > 126){
                                break;
                        }
                        $r = $i < $h - 3 ? 1 : 0;
                        for($lx = -$r; $lx <= $r; ++$lx){
                                for($lz = -$r; $lz <= $r; ++$lz){
                                        $id = $level->getBlockIdAt($x + $lx, $y + $i, $z + $lz);
                                        if($id === Block::AIR or $id === Block::SNOW_LAYER or $id === Block::SNOW){
                                                $level->setBlockIdAt($x + $lx, $y + $i, $z + $lz, Block::PACKED_ICE);
                                                $level->setBlockDataAt($x + $lx, $y + $i, $z + $lz, 0);
                                        }
                                }
                        }
                }
                return true;
        }

        /**
         * IcePatchFeature::place - the packed-ice patches.
         */
        public function placeIcePatch($x, $y, $z){
                $level = $this->level;
                $r = 2;
                for($lx = -$r; $lx <= $r; ++$lx){
                        for($lz = -$r; $lz <= $r; ++$lz){
                                $d = $lx * $lx + $lz * $lz;
                                if($d > $r * $r + 1){
                                        continue;
                                }
                                $id = $level->getBlockIdAt($x + $lx, $y, $z + $lz);
                                if($id === Block::AIR or $id === Block::SNOW_LAYER){
                                        $level->setBlockIdAt($x + $lx, $y, $z + $lz, Block::PACKED_ICE);
                                        $level->setBlockDataAt($x + $lx, $y, $z + $lz, 0);
                                }
                        }
                }
                return true;
        }

        /**
         * DesertWellFeature::place - the 1-in-500 desert wells.
         */
        public function placeDesertWell($x, $y, $z){
                $level = $this->level;
                $y += 1;

                for($lx = -2; $lx <= 2; ++$lx){
                        for($lz = -2; $lz <= 2; ++$lz){
                                $level->setBlockIdAt($x + $lx, $y - 1, $z + $lz, Block::SANDSTONE);
                                if(abs($lx) === 2 or abs($lz) === 2){
                                        $level->setBlockIdAt($x + $lx, $y, $z + $lz, Block::SANDSTONE);
                                        $level->setBlockIdAt($x + $lx, $y + 1, $z + $lz, Block::SANDSTONE);
                                        $level->setBlockIdAt($x + $lx, $y + 2, $z + $lz, Block::SANDSTONE);
                                        $level->setBlockIdAt($x + $lx, $y + 3, $z + $lz, Block::SLAB);
                                }else{
                                        $level->setBlockIdAt($x + $lx, $y - 2, $z + $lz, Block::SANDSTONE);
                                        if($lx === 0 and $lz === 0){
                                                $level->setBlockIdAt($x, $y - 2, $z, Block::WATER);
                                                $level->setBlockIdAt($x, $y - 1, $z, Block::WATER);
                                        }
                                }
                        }
                }
        }

        /**
         * SandFeature::place - addr 0x0060cef4: an underwater disc of
         * sand/gravel replacing dirt/grass (radius 2 + rand%(size-2)).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $id
         * @param int $size
         */
        private function placeSandPatch($x, $y, $z, $id, $size){
                $level = $this->level;

                if(!self::isWaterId($level->getBlockIdAt($x, $y, $z))){
                        return false;
                }

                $r = ($size - 2 === 0) ? 2 : 2 + ($this->random->genrandInt32() % ($size - 2));

                for($lx = -$r; $lx <= $r + 1; ++$lx){
                        for($lz = -$r; $lz <= $r + 1; ++$lz){
                                $dx = $x + $lx - $x;
                                $dz = $z + $lz - $z;
                                if($dx * $dx + $dz * $dz > $r * $r){
                                        continue;
                                }
                                for($ly = $y - 2; $ly <= $y + 3; ++$ly){
                                        $b = $level->getBlockIdAt($x + $lx, $ly, $z + $lz);
                                        if($b === Block::DIRT or $b === Block::GRASS){
                                                $level->setBlockIdAt($x + $lx, $ly, $z + $lz, $id);
                                                $level->setBlockDataAt($x + $lx, $ly, $z + $lz, 0);
                                        }
                                }
                        }
                }
                return true;
        }

        /**
         * ClayFeature::place - addr 0x0060ab2c: like the sand patches but
         * clay (radius 2 + rand%(size-2), size 4 -> 2 + rand%2).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        private function placeClayPatch($x, $y, $z){
                $level = $this->level;

                if(!self::isWaterId($level->getBlockIdAt($x, $y, $z))){
                        return false;
                }

                $r = 2 + ($this->random->genrandInt32() % 2);

                for($lx = -$r; $lx <= $r + 1; ++$lx){
                        for($lz = -$r; $lz <= $r + 1; ++$lz){
                                $dx = $x + $lx - $x;
                                $dz = $z + $lz - $z;
                                if($dx * $dx + $dz * $dz > $r * $r){
                                        continue;
                                }
                                for($ly = $y - 1; $ly < $y + 2; ++$ly){
                                        if($level->getBlockIdAt($x + $lx, $ly, $z + $lz) === Block::DIRT){
                                                $level->setBlockIdAt($x + $lx, $ly, $z + $lz, Block::CLAY_BLOCK);
                                                $level->setBlockDataAt($x + $lx, $ly, $z + $lz, 0);
                                        }
                                }
                        }
                }
                return true;
        }

        /* ==================================================================
         * FoliageColor::buildGrassColor - the biome colour blend
         * ==================================================================*/

        /**
         * FoliageColor::buildGrassColor(chunkMin, chunkMin + 16, ...) -
         * addr 0x00530ea0: per column, the 5x5 biome blend of the
         * per-biome grass colours + the noise/Random jitter, stored into
         * the chunk's biome colour array (what the 0.14 client renders).
         *
         * @param int $chunkX
         * @param int $chunkZ
         */
        private function buildGrassColors($chunkX, $chunkZ){
                $chunk = null;
                if(method_exists($this->level, 'getChunk')){
                        $chunk = $this->level->getChunk($chunkX, $chunkZ);
                }
                if($chunk === null){
                        return;
                }

                /*
                 * The 5x5 blend samples reach (x +-8, z +-8), so one 32x32
                 * biome area covers every sample of the whole chunk - one
                 * VoronoiZoom getArea instead of 6400 single lookups.
                 */
                $areaX = $this->baseX - 8;
                $areaZ = $this->baseZ - 8;
                $biomes = $this->biomeSource->getBiomeArea($areaX, $areaZ, 32, 32);

                $biomeAt = function($bx, $bz) use ($biomes, $areaX, $areaZ){
                        return $biomes[($bz - $areaZ) * 32 + ($bx - $areaX)];
                };

                $colorCache = [];

                for($z = 0; $z < 16; ++$z){
                        for($x = 0; $x < 16; ++$x){
                                $wx = $this->baseX + $x;
                                $wz = $this->baseZ + $z;

                                /* the 5x5 blend (non-swamp biome colours
                                 * are position-independent -> cached) */
                                $color = FoliageColor::blendGrass(
                                        $biomeAt,
                                        function($biomeId, $bx, $bz) use (&$colorCache){
                                                if(!isset($colorCache[$biomeId])){
                                                        $biome = Biome::getBiome($biomeId);
                                                        $colorCache[$biomeId] = ($biome !== null and $biome->getBaseId() !== Biome::SWAMP)
                                                                ? $biome->getGrassColorAt(0, 0) : null;
                                                }
                                                if($colorCache[$biomeId] !== null){
                                                        return $colorCache[$biomeId];
                                                }
                                                $biome = Biome::getBiome($biomeId);
                                                return $biome !== null ? $biome->getGrassColorAt($bx, $bz) : 0x8DB360;
                                        },
                                        $wx, $wz);

                                /* the per-column jitter (one genrand draw) */
                                $delta = FoliageColor::grassJitter($this->random, $wx, $wz);

                                $r = (((($color >> 16) & 0xFF) + $delta) & 0xFF);
                                $g = (((($color >> 8) & 0xFF) + $delta) & 0xFF);
                                $b = (($color & 0xFF) + $delta) & 0xFF;

                                $chunk->setBiomeColor($x, $z, $r, $g, $b);
                        }
                }
        }
}

