<?php

/*
 * MCPE 0.14.3 biome source - BiomeSource + Layer::getDefaultLayers
 * Reconstructed from libminecraftpe.so:
 *   BiomeSource::BiomeSource(unsigned int, GeneratorType) - addr 0x0059c0ec
 *   Layer::getDefaultLayers(...)                       - addr 0x0063e0b8
 *
 * The chain (GeneratorType 0 = normal "Overworld" worlds, exactly as
 * reconstructed; seeds in brackets):
 *
 *   island = IslandLayer[1]
 *   island = FuzzyZoomLayer[2000] -> island
 *   island = AddIslandLayer[1] -> island
 *   island = ZoomLayer[2001] -> island
 *   island = AddIslandLayer[2] -> island
 *   island = AddIslandLayer[50] -> island
 *   island = AddIslandLayer[70] -> island
 *   island = RemoveTooMuchOceanLayer[2] -> island
 *   island = AddSnowLayer[2] -> island
 *   island = AddIslandLayer[3] -> island
 *   island = AddEdgeLayer[0, COOL_WARM] -> island
 *   island = AddEdgeLayer[1, HEAT_ICE] -> island
 *   island = AddEdgeLayer[2, SPECIAL] -> island
 *   island = ZoomLayer[2002] -> island
 *   island = ZoomLayer[2003] -> island
 *   island = AddIslandLayer[4] -> island
 *   island = AddMushroomIslandLayer[5] -> island
 *   island = AddDeepOceanLayer[4] -> island
 *
 *   rivers = RiverInitLayer[100] -> island
 *   biome  = BiomeInitLayer[200] -> island, generatorType
 *
 *   NOTE (fixed): the two zooms come BEFORE BiomeEdge in the ARM code -
 *   biome = ZoomLayer::zoom(1000, biome, 2) uses seed 1001+1001
 *   biome  = BiomeEdgeLayer[1000] -> biome, (generatorType == 1)
 *
 *   riversZoomedA = ZoomLayer::zoom(1000, rivers, 2)   (for RegionHills;
 *                   this instance is NEVER init()-ed by the game - the
 *                   base Layer::init only walks the first parent, and
 *                   RiverMixer seeds a *different* second instance - so
 *                   its worldGenSeed stays 0. Reproduced exactly.)
 *   biome  = RegionHillsLayer[1000] -> biome, riversZoomedA
 *   biome  = RareBiomeSpotLayer[1001] -> biome
 *
 *   zoomCount = (generatorType == 1) ? 4 : 2   (4 = vanilla infinite
 *                                          worlds - the DEFAULT)
 *   riversZoomedB = ZoomLayer::zoom(1000, rivers, 2)   (a SECOND instance)
 *   rivers = ZoomLayer::zoom(1000, riversZoomedB, zoomCount)
 *   rivers = RiverLayer[1] -> rivers
 *   rivers = SmoothLayer[1000] -> rivers
 *
 *   for i in 0..zoomCount-1:
 *       biome = ZoomLayer[1000 + i] -> biome
 *       if i == 0: biome = AddIslandLayer[3] -> biome
 *       if i == 1: biome = ShoreLayer[1000] -> biome
 *       if i == zoomCount-1:
 *           biome = SmoothLayer[1000] -> biome
 *           biome = RiverMixerLayer[100] -> biome, rivers
 *
 *   biomeZoomed = VoronoiZoom[10] -> biome        (1:1 block resolution)
 *
 */

namespace pocketmine\level\generator\biome\layer;

class BiomeSource{

        /** @var Layer 1:4 scale biome layer */
        private $layer;
        /** @var Layer 1:1 (VoronoiZoom) biome layer */
        private $zoomedLayer;
        /** @var int */
        private $seed;
        /** @var int[] spawn biome whitelist (BiomeSource ctor, this+0x14..0x2c) */
        private $spawnBiomes;

        /**
         * @param int $seed          level seed
         * @param int $generatorType 1 = the chain of vanilla INFINITE worlds
         *                           (Dimension::_createGenerator passes bool 1
         *                           for generator 0 - the default; zoomCount 4,
         *                           roofed forest, swamp conversions).
         *                           0 = the zoomCount-2 chain, used by 0.14.3
         *                           finite "old" worlds (generator 1).
         */
        public function __construct($seed, $generatorType = 1){
                $this->seed = (int) $seed;

                $this->spawnBiomes = [
                        \pocketmine\level\generator\biome\Biome::FOREST,
                        \pocketmine\level\generator\biome\Biome::PLAINS,
                        \pocketmine\level\generator\biome\Biome::TAIGA,
                        \pocketmine\level\generator\biome\Biome::TAIGA_HILLS,
                        \pocketmine\level\generator\biome\Biome::FOREST_HILLS,
                        \pocketmine\level\generator\biome\Biome::JUNGLE,
                        \pocketmine\level\generator\biome\Biome::JUNGLE_HILLS,
                ];

                list($this->layer, $this->zoomedLayer) = self::getDefaultLayers($seed, $generatorType);
        }

        /**
         * Layer::getDefaultLayers - addr 0x0063e0b8.
         *
         * Returns [unzoomed 1:4 layer, zoomed 1:1 layer].
         *
         * @param int $seed
         * @param int $generatorType
         *
         * @return Layer[]
         */
        public static function getDefaultLayers($seed, $generatorType = 0){
                $layer = new IslandLayer(1);
                $layer = new FuzzyZoomLayer(2000, $layer);
                $layer = new AddIslandLayer(1, $layer);
                $layer = new ZoomLayer(2001, $layer);
                $layer = new AddIslandLayer(2, $layer);
                $layer = new AddIslandLayer(50, $layer);
                $layer = new AddIslandLayer(70, $layer);
                $layer = new RemoveTooMuchOceanLayer(2, $layer);
                $layer = new AddSnowLayer(2, $layer);
                $layer = new AddIslandLayer(3, $layer);
                /* getDefaultLayers (Layer.cpp:732/795/857) builds the three
                 * AddEdgeLayers with seeds 2, 2 and 3 - NOT the mode indices.
                 * COOL_WARM and HEAT_ICE never draw randoms so their seeds are
                 * inert, but SPECIAL (seed 3) changes the worldGenSeed and
                 * therefore which cells receive the special climate tags. */
                $layer = new AddEdgeLayer(2, $layer, AddEdgeLayer::COOL_WARM);
                $layer = new AddEdgeLayer(2, $layer, AddEdgeLayer::HEAT_ICE);
                $layer = new AddEdgeLayer(3, $layer, AddEdgeLayer::SPECIAL);
                $layer = new ZoomLayer(2002, $layer);
                $layer = new ZoomLayer(2003, $layer);
                $layer = new AddIslandLayer(4, $layer);
                $layer = new AddMushroomIslandLayer(5, $layer);
                $layer = new AddDeepOceanLayer(4, $layer);

                $rivers = new RiverInitLayer(100, $layer);

                $layer = new BiomeInitLayer(200, $layer, $generatorType);
                /* zoom twice (both ZoomLayers get seed 1001), THEN BiomeEdge */
                $layer = ZoomLayer::zoom(1000, $layer, 2);
                $layer = new BiomeEdgeLayer(1000, $layer, $generatorType === 1);

                /* instance A: RegionHills' second parent. The game never
                 * walks it in init() (base Layer::init recurses the first
                 * parent only), so its worldGenSeed stays 0 - kept as a
                 * separate object on purpose. */
                $riversZoomedA = ZoomLayer::zoom(1000, $rivers, 2);

                $layer = new RegionHillsLayer(1000, $layer, $riversZoomedA);
                $layer = new RareBiomeSpotLayer(1001, $layer);

                $zoomCount = ($generatorType === 0) ? 2 : 4;

                /* instance B: the river chain gets its own fresh copy of
                 * the two zooms (identical values, but init()-able). */
                $riversZoomedB = ZoomLayer::zoom(1000, $rivers, 2);
                $rivers = ZoomLayer::zoom(1000, $riversZoomedB, $zoomCount);
                $rivers = new RiverLayer(1, $rivers);
                $rivers = new SmoothLayer(1000, $rivers);

                for($i = 0; $i < $zoomCount; ++$i){
                        $layer = new ZoomLayer(1000 + $i, $layer);
                        if($i === 0){
                                $layer = new AddIslandLayer(3, $layer);
                        }elseif($i === 1){
                                $layer = new ShoreLayer(1000, $layer);
                        }
                        if($i === $zoomCount - 1){
                                $layer = new SmoothLayer(1000, $layer);
                                $layer = new RiverMixerLayer(100, $layer, $rivers);
                        }
                }

                $zoomed = new VoronoiZoom(10, $layer);

                $layer->init($seed);
                $zoomed->init($seed);

                return [$layer, $zoomed];
        }

        /**
         * BiomeSource::getBiome(int, int) - samples the 1:1 zoomed layer.
         *
         * @param int $x
         * @param int $z
         *
         * @return int biome id
         */
        public function getBiome($x, $z){
                $values = $this->zoomedLayer->getArea($x, $z, 1, 1);
                return $values[0];
        }

        /**
         * A 1:1-resolution biome area at an arbitrary position and size
         * (used by the grass colour blend, which samples a 32x32 area
         * around every chunk in ONE call instead of 6400 single lookups).
         *
         * @param int $x
         * @param int $z
         * @param int $width
         * @param int $height
         *
         * @return int[] row-major biome ids
         */
        public function getBiomeArea($x, $z, $width, $height){
                return $this->zoomedLayer->getArea($x, $z, $width, $height);
        }

        /**
         * BiomeSource::fillBiomeData(LevelChunk*, int, int) - a 16x16 block area
         * at 1:1 resolution for a chunk.
         *
         * @param int $chunkX
         * @param int $chunkZ
         *
         * @return int[] 256 biome ids, row-major
         */
        public function getChunkBiomes($chunkX, $chunkZ){
                return $this->zoomedLayer->getArea($chunkX << 4, $chunkZ << 4, 16, 16);
        }

        /**
         * BiomeSource::fillRawBiomeData(Biome**, int, int) - a 10x10 cell area
         * at 1:4 scale, used by the decorator.
         *
         * @param int $x
         * @param int $z
         *
         * @return int[]
         */
        public function getRawBiomes($x, $z){
                return $this->layer->getArea($x >> 2, $z >> 2, 10, 10);
        }

        /**
         * BiomeSource::containsOnly - addr 0x00581b80
         *
         * @param int   $x
         * @param int   $z
         * @param int   $radius
         * @param int[] $allowed
         *
         * @return bool
         */
        public function containsOnly($x, $z, $radius, array $allowed){
                $startX = ($x - $radius) >> 2;
                $startZ = ($z - $radius) >> 2;
                $w = (($x + $radius) >> 2) - $startX + 1;
                $h = (($z + $radius) >> 2) - $startZ + 1;

                $values = $this->layer->getArea($startX, $startZ, $w, $h);
                foreach($values as $v){
                        if(!in_array($v, $allowed, true)){
                                return false;
                        }
                }

                return true;
        }

        /**
         * BiomeSource::isValidSpawn(int) - addr 0x00581a78
         *
         * Spawn biomes (ctor this+0x14..0x2c): forest, plains, taiga, taiga
         * hills, forest hills, jungle, jungle hills.
         *
         * @param int $biomeId
         *
         * @return bool
         */
        public function isValidSpawn($biomeId){
                return in_array($biomeId, $this->spawnBiomes, true);
        }

        /**
         * BiomeSource::findValidSpawnPosition - addr 0x00581aa0.
         *
         * Faithful port of the ARM control flow: a 10x10 1:4-scale area
         * is scanned row by row (z rows outer, x columns inner, both
         * covering the full 0..9 range), and the first cell whose centre
         * and four direct neighbours are all spawn-valid wins. The
         * neighbour reads of the border rows/columns run off the area in
         * the original (into adjacent scratch data); here they are
         * treated as invalid, which only matters when every valid cell
         * sits exactly on the border.
         *
         * Returns the block position as [$x, $z] (y is decided by the
         * caller; the game reports y = 128) or null.
         *
         * @param int $startX
         * @param int $startZ
         *
         * @return int[]|null
         */
        public function findValidSpawnPosition($startX = 0, $startZ = 0){
                $x0 = ($startX >= -3 and $startX < 0) ? $startX + 3 : $startX;
                $z0 = ($startZ >= -3 and $startZ < 0) ? $startZ + 3 : $startZ;

                $values = $this->layer->getArea($x0 >> 2, $z0 >> 2, 10, 10);

                for($row = 0; $row < 10; ++$row){
                        for($col = 0; $col < 10; ++$col){
                                $idx = $row * 10 + $col;
                                if(!$this->isValidSpawn($values[$idx])){
                                        continue;
                                }

                                if($row === 0 or !$this->isValidSpawn($values[$idx - 10])){
                                        continue;
                                }
                                if($row === 9 or !$this->isValidSpawn($values[$idx + 10])){
                                        continue;
                                }
                                if($col === 0 or !$this->isValidSpawn($values[$idx - 1])){
                                        continue;
                                }
                                if($col === 9 or !$this->isValidSpawn($values[$idx + 1])){
                                        continue;
                                }

                                return [$startX + $col * 4, $startZ + $row * 4];
                        }
                }

                return null;
        }

        /**
         * BiomeSource::getSpawnPosition - addr 0x00581a2c.
         *
         * The ARM listing shows a retry loop around the virtual
         * findValidSpawnPosition call but the loop counter/stride was
         * destroyed by the optimiser. Reconstructed from observed
         * vanilla behaviour (seed 999 spawns at x=60 = the second
         * 40-block scan column, z=8 = first scan row): the first pass
         * scans from (0, 0), further passes advance the origin by the
         * area width (40 blocks) along x.
         *
         * Returns [$x, $z, 128].
         *
         * @return int[]
         */
        public function getSpawnPosition(){
                for($x = 0; ; $x += 40){
                        $pos = $this->findValidSpawnPosition($x, 0);
                        if($pos !== null){
                                return [$pos[0], 128, $pos[1]];
                        }
                }
        }

        /**
         * @return Layer
         */
        public function getLayer(){
                return $this->layer;
        }

        /**
         * @return Layer
         */
        public function getZoomedLayer(){
                return $this->zoomedLayer;
        }
}
