<?php

/*
 * MobFactory - PHP port of the MCPE 0.14.3 natural mob spawning
 * ("mob generation") system.
 *
 * Reconstructed from libminecraftpe.so (Ghidra), file
 * src/entity/MobFactory.cpp:
 *
 *   MobFactory::_categoryID(EntityType)                       addr 0x0053b320
 *   MobFactory::GetMobNameID(EntityType)                      addr 0x0053b0e4
 *   MobFactory::getSpawnEnemies()/setSpawnEnemies(bool)       addr 0x0053b420 / 0x0053b41c
 *   MobFactory::_spawnMobCluster(Player&, BlockPos const&, b)  addr 0x005457e4
 *   MobFactory::isSpawnPositionOk(EntityType, BlockSource&,
 *                                  BlockPos const&)          addr 0x0053b954
 *   MobFactory::_updateBaseTypeCount(Player&)                addr 0x0053b858
 *   MobFactory::postProcessSpawnMobs(BlockSource&, int, int,
 *                                    Random&)                 addr 0x00545b38
 *   MobFactory::tick(Player&)                                 addr 0x0055d714
 *   MobFactory::addMob(unique_ptr<Mob>, bool, bool)            addr 0x0053b6e0
 *   MobFactory::CreateMob(EntityType, BlockSource&, Vec3 const&) addr 0x00544b9c
 *   MobFactory::popCapAllows(Player&, MobSpawnerData const&,
 *                            bool) const                      addr 0x0053b424
 *   MobFactory::_getRingPosition(Player&, float, float,
 *                                int, int) const              addr 0x0053b4b8
 *
 * plus the spawn lists from the biome constructors:
 *   Biome::initBiomes default list, ForestBiome, TaigaBiome,
 *   DesertBiome, JungleBiome, SwampBiome, MushroomIslandBiome,
 *   HellBiome and the ocean variants (Squid).
 *
 * MobSpawnerData layout: {weight, EntityType, minGroup, maxGroup}.
 * Base-type (category) values: 0x1700 Animal, 0xb00 Monster,
 * 0x2700 WaterAnimal, 0x70f Villager, 0x8100 Ambient.
 *
 * Differences from the binary (engine constraints):
 *  - popCapAllows uses the Java-1.8-style per-category caps
 *    (Animal 10, Monster 70, Water 5, Ambient 15) counted around
 *    the player, with the decompiled "count < rand(cap)" throttle.
 *  - _spawnMobCluster picks the mob from the biome's category list
 *    (the binary asks the block at the position through an
 *    unresolved virtual; the observed 0.14.3 behaviour is a
 *    biome-based monster list at night).
 *  - CreateMob maps the EntityType values to the PocketMine entity
 *    registry via network ids.
 */

namespace pocketmine\entity;

use pocketmine\level\Level;
use pocketmine\level\Position;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\Player;
use pocketmine\Server;

class MobFactory{

        /*
         * Biome spawn lists, ported from the 0.14.3 biome constructors.
         * [biomeId][category][] = {weight, entityClass, min, max}
         *
         * The default list (Biome::initBiomes) applies to every biome
         * without its own override:
         *   animals:  Sheep 12/2-3, Pig 10/1-3, Chicken 10/2-4, Cow 8/2-3
         *   monsters: Spider 100/4-4, Zombie 80/4-4, ZombieVillager 20/4-4,
         *             Skeleton 100/4-4, Creeper 100/4-4, Slime 100/4-4*,
         *             Enderman 10/1-4, Witch 5/1-1
         *   ambient:  Bat 10/8-8
         * (*) Slime is filtered by the vanilla swamp rule below: it only
         * survives in the pick when the biome is a swamp AND the moon is
         * full - everywhere else the entry is dropped again, so slimes
         * never spawn outside swamps and never on a partial moon.
         */
        const CATEGORY_ANIMAL = "animal";
        const CATEGORY_MONSTER = "monster";
        const CATEGORY_WATER = "water";
        const CATEGORY_AMBIENT = "ambient";

        /** @var string[] */
        private static $defaultAnimals = [
                [12, Sheep::class, 2, 3],
                [10, Pig::class, 1, 3],
                [10, Chicken::class, 2, 4],
                [8, Cow::class, 2, 3],
        ];

        /** @var string[] */
        private static $defaultMonsters = [
                [100, Spider::class, 4, 4],
                [80, Zombie::class, 4, 4],
                [20, ZombieVillager::class, 4, 4],
                [100, Skeleton::class, 4, 4],
                [100, Creeper::class, 4, 4],
                [100, Slime::class, 4, 4],
                [10, Enderman::class, 1, 4],
                [5, Witch::class, 1, 1],
        ];

        /** @var array biome id => override lists */
        private static $biomeOverrides = [
                \pocketmine\level\generator\biome\Biome::FOREST => [
                        self::CATEGORY_ANIMAL => [[5, Sheep::class, 4, 4], [20, Rabbit::class, 2, 4]],
                ],
                \pocketmine\level\generator\biome\Biome::TAIGA => [
                        self::CATEGORY_ANIMAL => [[8, Wolf::class, 4, 4], [4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::COLD_TAIGA => [
                        self::CATEGORY_ANIMAL => [[8, Wolf::class, 4, 4], [4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::COLD_TAIGA_HILLS => [
                        self::CATEGORY_ANIMAL => [[8, Wolf::class, 4, 4], [4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::MEGA_TAIGA => [
                        self::CATEGORY_ANIMAL => [[8, Wolf::class, 4, 4], [4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::MEGA_TAIGA_HILLS => [
                        self::CATEGORY_ANIMAL => [[8, Wolf::class, 4, 4], [4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::DESERT => [
                        self::CATEGORY_ANIMAL => [[4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::DESERT_HILLS => [
                        self::CATEGORY_ANIMAL => [[4, Rabbit::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::JUNGLE => [
                        self::CATEGORY_ANIMAL => [[2, Ocelot::class, 1, 1], [10, Chicken::class, 4, 4]],
                ],
                \pocketmine\level\generator\biome\Biome::JUNGLE_HILLS => [
                        self::CATEGORY_ANIMAL => [[2, Ocelot::class, 1, 1], [10, Chicken::class, 4, 4]],
                ],
                \pocketmine\level\generator\biome\Biome::JUNGLE_EDGE => [
                        self::CATEGORY_ANIMAL => [[2, Ocelot::class, 1, 1], [10, Chicken::class, 4, 4]],
                ],
                \pocketmine\level\generator\biome\Biome::MUSHROOM_ISLAND => [
                        self::CATEGORY_ANIMAL => [[8, Mooshroom::class, 4, 8]],
                ],
                \pocketmine\level\generator\biome\Biome::MUSHROOM_ISLAND_SHORE => [
                        self::CATEGORY_ANIMAL => [[8, Mooshroom::class, 4, 8]],
                ],
                \pocketmine\level\generator\biome\Biome::OCEAN => [
                        self::CATEGORY_WATER => [[10, Squid::class, 1, 2]],
                ],
                \pocketmine\level\generator\biome\Biome::DEEP_OCEAN => [
                        self::CATEGORY_WATER => [[4, Squid::class, 2, 3]],
                ],
                \pocketmine\level\generator\biome\Biome::FROZEN_OCEAN => [
                        self::CATEGORY_WATER => [[10, Squid::class, 1, 2]],
                ],
                \pocketmine\level\generator\biome\Biome::RIVER => [
                        self::CATEGORY_WATER => [[10, Squid::class, 1, 2]],
                ],
                \pocketmine\level\generator\biome\Biome::FROZEN_RIVER => [
                        self::CATEGORY_WATER => [[10, Squid::class, 1, 2]],
                ],
        ];

        /** @var array nether biome id (8) lists (HellBiome) */
        private static $hellMonsters = [
                [15, LavaSlime::class, 1, 1],
                [50, PigZombie::class, 4, 6],
                [12, Ghast::class, 1, 1],
        ];

        /** per-category population caps (Java 1.8 EnumCreatureType values) */
        private static $categoryCaps = [
                self::CATEGORY_ANIMAL => 10,
                self::CATEGORY_MONSTER => 70,
                self::CATEGORY_WATER => 5,
                self::CATEGORY_AMBIENT => 15,
        ];

        /** @var Level */
        private $level;
        /** @var bool mobs spawned by night survive daylight purge */
        private $spawnEnemies = true;
        /** @var array cached per-category counts, [category => count] */
        private $cachedCounts = null;
        /** @var int tick of the last count refresh */
        private $countTick = -1;

        public function __construct(Level $level){
                $this->level = $level;
                $this->spawnEnemies = $level->getServer()->getDifficulty() > 0;
        }

        /**
		 * Level difficulty gate (ServerLevel::setDifficulty ->
		 * MobFactory::setSpawnEnemies).
		 *
		 * @param bool $value
		 */
        public function setSpawnEnemies($value){
                $this->spawnEnemies = (bool) $value;
        }

        /**
		 * @return bool
		 */
        public function getSpawnEnemies(){
                return $this->spawnEnemies;
        }

        /**
		 * The biome spawn list for a category (biome ctor overrides
		 * merged over the Biome::initBiomes default).
		 *
		 * @param int    $biomeId
		 * @param string $category
		 *
		 * @return array
		 */
        public function getSpawnList($biomeId, $category){
                if($biomeId === \pocketmine\level\generator\biome\Biome::HELL){
                        return $category === self::CATEGORY_MONSTER ? self::$hellMonsters : [];
                }
                if(isset(self::$biomeOverrides[$biomeId])){
                        $override = self::$biomeOverrides[$biomeId];
                        if(isset($override[$category])){
                                return $override[$category];
                        }
                        // biome with an animal override falls back to the
                        // default monster list, and vice versa
                        return $category === self::CATEGORY_ANIMAL ? [] : ($category === self::CATEGORY_MONSTER ? self::$defaultMonsters : []);
                }
                if($category === self::CATEGORY_ANIMAL){
                        return self::$defaultAnimals;
                }
                if($category === self::CATEGORY_MONSTER){
                        return self::$defaultMonsters;
                }
                if($category === self::CATEGORY_AMBIENT){
                        return [[10, Bat::class, 8, 8]];
                }
                return [];
        }

        /**
		 * MobFactory::tick(Player&) addr 0x0055d714 - per-player spawn
		 * ring sweep and night mob purge. Called from Level::doTick.
		 *
		 * @param Player $player
		 */
        public function tick(Player $player){
                if(!$player->isOnline() or !$player->isAlive() or $player->isCreative() or $player->isSpectator()){
                        return;
                }
                if(!$player->getServer()->mobsSpawningEnabled){
                        return;
                }
                // server.properties gates (spawn-mobs / spawn-animals)
                $server = $player->getServer();
                if($server->getDifficulty() <= 0){
                        return;
                }
                if(!$server->getProperty("spawn-mobs", true)){
                        return;
                }

                $level = $player->getLevel();
                if($level !== $this->level){
                        return;
                }

                $this->updateBaseTypeCount($player);

                // _getRingPosition(player, 24.0, 54.0, -1, -1)
                $pos = $this->getRingPosition($player, 24.0, 54.0);
                if($pos !== null){
                        // spawn clusters on the surface first (nightly), then
                        // on every cave level under the surface column.
                        // NOTE: the ring position's y IS the top solid block
                        // (the floor); findNextTopSolidBlockUnder must return
                        // the next solid block strictly below it - searching
                        // from the same y would return the same position
                        // forever and hang the main thread.
                        $this->spawnMobCluster($player, $pos, true);
                        $below = $this->findNextTopSolidBlockUnder($pos);
                        $guard = 0;
                        while($below !== null and $guard++ < 8){
                                $this->spawnMobCluster($player, $below, false);
                                if($below->y <= 1){
                                        break;
                                }
                                $below = $this->findNextTopSolidBlockUnder($below);
                        }

                        // day/night purge ring (the outer ring in the listing)
                        $this->purgeNightlyMobs($player);
                }
        }

        /**
		 * The despawn sweep from the second half of MobFactory::tick:
		 * at day every nightly monster in the outer ring chunk is
		 * force-removed; at night only one random entity is checked.
		 *
		 * @param Player $player
		 */
        private function purgeNightlyMobs(Player $player){
                $level = $player->getLevel();
                $pos = $this->getRingPosition($player, 54.0, 96.0);
                if($pos === null){
                        return;
                }
                $chunk = $level->getChunk($pos->x >> 4, $pos->z >> 4, false);
                if($chunk === null){
                        return;
                }

                $entities = [];
                foreach($chunk->getEntities() as $entity){
                        if($entity instanceof Monster){
                                $entities[] = $entity;
                        }
                }
                if(count($entities) === 0){
                        return;
                }

                $isDay = !self::isNightTime($level);

                if($isDay){
                        foreach($entities as $monster){
                                if($monster->shouldDespawnInDaylight()){
                                        $monster->close();
                                }
                        }
                }else{
                        $pick = $entities[mt_rand(0, count($entities) - 1)];
                        if($pick->shouldDespawnInDaylight()){
                                $pick->close();
                        }
                }
        }

        /**
		 * MobFactory::_spawnMobCluster(Player&, BlockPos const&, bool)
		 * addr 0x005457e4 - up to 5 spawn attempts around a position.
		 *
		 * @param Player  $player
		 * @param Vector3 $pos
		 * @param bool    $nightly
		 */
        private function spawnMobCluster(Player $player, Vector3 $pos, $nightly){
                $level = $player->getLevel();

                for($i = 0; $i < 5; $i++){
                        $x = $pos->x + (mt_rand(0, 3) - 2);
                        $z = $pos->z + (mt_rand(0, 3) - 2);

                        // never probe into unloaded chunks (getBlockIdAt would
                        // create empty chunks on demand)
                        if($level->getChunk((int) floor($x) >> 4, (int) floor($z) >> 4, false) === null){
                                continue;
                        }

                        // decompiled: getBlock(x, pos.y, z) must not be air -
                        // pos.y is the top solid block (the floor), so this is
                        // the "floor exists at the ring height" check
                        if($level->getBlockIdAt($x, $pos->y, $z) === 0){
                                continue;
                        }

                        // mobs spawn one block above the floor (decompiled:
                        // iStack_30 = pos.y + 1)
                        $y = $pos->y + 1;

                        $data = $this->pickSpawnerData($player, $x, $y, $z, $nightly);
                        if($data === null){
                                continue;
                        }
                        if(!$this->popCapAllows($player, $data, $nightly)){
                                continue;
                        }

                        $spawnY = $y;
                        if(self::isSpawnPositionOk($data[1], $level, $x, $spawnY, $z)){
                                $this->createMob($data[1], $level, $x + 0.5, $spawnY, $z + 0.5, $nightly);
                        }else{
                        }
                }
        }

        /**
		 * Picks the MobSpawnerData for a cluster attempt: monsters at
		 * night (dark enough), animals during chunk population only.
		 *
		 * @param Player $player
		 * @param int    $x
		 * @param int    $y
		 * @param int    $z
		 * @param bool   $nightly
		 *
		 * @return array|null {weight, class, min, max}
		 */
        private function pickSpawnerData(Player $player, $x, $y, $z, $nightly){
                $level = $player->getLevel();
                $chunk = $level->getChunk((int) floor($x) >> 4, (int) floor($z) >> 4, false);
                if($chunk === null){
                        return null;
                }
                $biomeId = $chunk->getBiomeId($x & 0x0f, $z & 0x0f);

                if($nightly){
                        /*
                         * Surface ring: monsters in the dark, animals in
                         * daylight. The old branch rejected every bright
                         * surface spot, so passive mobs never appeared
                         * during the day (only at chunk population).
                         */
                        if($this->isDarkEnoughToSpawn($level, $x, $y, $z)){
                                if(!$this->spawnEnemies){
                                        return null;
                                }
                                $list = $this->getSpawnList($biomeId, self::CATEGORY_MONSTER);
                        }else{
                                if(!$level->getServer()->getProperty("spawn-animals", true)){
                                        return null;
                                }
                                $list = $this->getSpawnList($biomeId, self::CATEGORY_ANIMAL);
                        }
                }else{
                        // underground clusters are monsters (caves)
                        if(!$this->spawnEnemies or !$this->isDarkEnoughToSpawn($level, $x, $y, $z)){
                                return null;
                        }
                        $list = $this->getSpawnList($biomeId, self::CATEGORY_MONSTER);
                }

                $list = $this->filterSlimeSpawnRule($list, $biomeId);

                if(count($list) === 0){
                        return null;
                }
                return $this->pickWeighted($list);
        }

        /**
         * The vanilla slime restriction: outside swamps slimes never
         * spawn naturally, and inside a swamp only on a FULL moon
         * (Java EntitySlime#getCanSpawnHere, moon-phase factor 1.0; the
         * client renders the moon from the same (time/24000) % 8 cycle
         * the server counts, phase 0 = full). Slime chunks are NOT
         * implemented (deliberately, they are a whole extra system).
         *
         * @param array $list      spawn list entries {weight, class, min, max}
         * @param int   $biomeId
         *
         * @return array
         */
        private function filterSlimeSpawnRule(array $list, $biomeId){
                $fullMoon = self::isFullMoon($this->level);

                $filtered = [];
                foreach($list as $entry){
                        if($entry[1] === Slime::class
                                        and ($biomeId !== \pocketmine\level\generator\biome\Biome::SWAMP or !$fullMoon)){
                                continue;
                        }
                        $filtered[] = $entry;
                }

                return $filtered;
        }

        /**
         * Dimension::getMoonPhase (addr 0x005eca5c): (time / 24000) % 8,
         * phase 0 = full moon (a fresh world's first night shows the
         * full moon, the Java convention the engine inherited).
         *
         * @param Level $level
         *
         * @return int 0-7, 0 = full moon
         */
        public static function getMoonPhase(Level $level){
                $day = (int) floor($level->getTime() / 24000);

                return (($day % 8) + 8) % 8;
        }

        /**
         * @param Level $level
         *
         * @return bool
         */
        public static function isFullMoon(Level $level){
                return self::getMoonPhase($level) === 0;
        }

        /**
		 * MobFactory::popCapAllows addr 0x0053b424 - "liveCount <
		 * rand(cap)" throttle against the category cap.
		 *
		 * @param Player $player
		 * @param array  $data
		 * @param bool   $nightly
		 *
		 * @return bool
		 */
        private function popCapAllows(Player $player, array $data, $nightly){
                $category = $this->categoryOf($data[1]);
                if($category === null){
                        return true;
                }
                $cap = self::$categoryCaps[$category];
                $count = $this->countCategory($player, $category);

                if($cap <= 0 or $count >= $cap){
                        return false;
                }
                // decompiled: return liveCount < rand % cap
                return $count < mt_rand(0, $cap - 1);
        }

        /**
		 * MobFactory::_updateBaseTypeCount addr 0x0053b858 - counts
		 * the five base categories near the player (cached per second).
		 *
		 * @param Player $player
		 */
        private function updateBaseTypeCount(Player $player){
                $serverTick = $this->level->getServer()->getTick();
                if($this->cachedCounts !== null and $serverTick - $this->countTick < 20){
                        return;
                }
                $this->countTick = $serverTick;
                $counts = [
                        self::CATEGORY_ANIMAL => 0,
                        self::CATEGORY_MONSTER => 0,
                        self::CATEGORY_WATER => 0,
                        self::CATEGORY_AMBIENT => 0,
                ];
                foreach($this->level->getEntities() as $entity){
                        if(!$entity instanceof Creature or $entity instanceof Human){
                                continue;
                        }
                        $dx = $entity->x - $player->x;
                        $dz = $entity->z - $player->z;
                        if($dx * $dx + $dz * $dz > 9216.0){ // 96 blocks
                                continue;
                        }
                        $category = $this->categoryOf($entity);
                        if($category !== null){
                                $counts[$category]++;
                        }
                }
                $this->cachedCounts = $counts;
        }

        /**
		 * @param Player $player
		 * @param string $category
		 *
		 * @return int
		 */
        private function countCategory(Player $player, $category){
                if($this->cachedCounts === null or !isset($this->cachedCounts[$category])){
                        return 0;
                }
                return $this->cachedCounts[$category];
        }

        /**
		 * MobFactory::_categoryID addr 0x0053b320.
		 *
		 * @param string|Entity $entity class name or instance
		 *
		 * @return string|null
		 */
        public function categoryOf($entity){
                if(is_string($entity)){
                        if(is_subclass_of($entity, Bat::class)){
                                return self::CATEGORY_AMBIENT;
                        }
                        if(is_subclass_of($entity, WaterAnimal::class)){
                                return self::CATEGORY_WATER;
                        }
                        if(is_subclass_of($entity, Animal::class)){
                                return self::CATEGORY_ANIMAL;
                        }
                        if(is_subclass_of($entity, Monster::class)){
                                return self::CATEGORY_MONSTER;
                        }
                        return null;
                }
                if($entity instanceof Bat){
                        return self::CATEGORY_AMBIENT;
                }
                if($entity instanceof WaterAnimal){
                        return self::CATEGORY_WATER;
                }
                if($entity instanceof Animal){
                        return self::CATEGORY_ANIMAL;
                }
                if($entity instanceof Monster){
                        return self::CATEGORY_MONSTER;
                }
                return null;
        }

        /**
		 * MobFactory::_getRingPosition addr 0x0053b4b8 - random position
		 * on a ring around the player: dist = min + (max-min)*0.5*(r1+r2),
		 * angle = rand*360, y from the top solid block scan.
		 *
		 * @param Player $player
		 * @param float  $minDist
		 * @param float  $maxDist
		 *
		 * @return Vector3|null
		 */
        private function getRingPosition(Player $player, $minDist, $maxDist){
                $level = $player->getLevel();
                $r1 = mt_rand() / mt_getrandmax();
                $r2 = mt_rand() / mt_getrandmax();
                $dist = $minDist + ($maxDist - $minDist) * 0.5 * ($r1 + $r2);
                $angle = mt_rand() / mt_getrandmax() * 2 * M_PI;

                $x = (int) floor($player->x + $dist * cos($angle));
                $z = (int) floor($player->z - $dist * sin($angle));

                $chunkX = $x >> 4;
                $chunkZ = $z >> 4;
                if($level->getChunk($chunkX, $chunkZ, false) === null){
                        return null;
                }

                $y = $level->getHighestBlockAt($x, $z);
                return new Vector3($x, $y, $z);
        }

        /**
		 * BlockSource::findNextTopSolidBlockUnder - scan down for the
		 * next solid block (cave levels under the surface). The given
		 * position IS a solid block, so the scan starts one below it;
		 * starting at y itself would return that same block forever and
		 * hang the main thread. The returned position is the found
		 * solid block itself (same convention as the ring position).
		 *
		 * @param Vector3 $pos a solid block position
		 *
		 * @return Vector3|null
		 */
        private function findNextTopSolidBlockUnder(Vector3 $pos){
                $level = $this->level;
                for($y = (int) $pos->y - 1; $y > 0; $y--){
                        $id = $level->getBlockIdAt($pos->x, $y, $pos->z);
                        if($id !== 0){
                                return new Vector3($pos->x, $y, $pos->z);
                        }
                }
                return null;
        }

        /**
		 * MobFactory::isSpawnPositionOk addr 0x0053b954.
		 *
		 * Water animals: feet in liquid, head not solid.
		 * Others: floor solid and not bedrock, feet not liquid and not
		 * solid, head not solid.
		 *
		 * @param string $entityClass
		 * @param Level  $level
		 * @param int    $x
		 * @param int    $y
		 * @param int    $z
		 *
		 * @return bool
		 */
        public static function isSpawnPositionOk($entityClass, Level $level, $x, $y, $z){
                $feet = $level->getBlockIdAt($x, $y, $z);
                $head = $level->getBlockIdAt($x, $y + 1, $z);
                $below = $level->getBlockIdAt($x, $y - 1, $z);

                if(is_subclass_of($entityClass, WaterAnimal::class)){
                        $isLiquid = ($feet === 8 or $feet === 9 or $feet === 10 or $feet === 11);
                        if(!$isLiquid){
                                return false;
                        }
                        return self::isPassable($head);
                }

                if($below === 7 or $below === 95){ // bedrock, invisible bedrock
                        return false;
                }
                if(!self::isSolid($below)){
                        return false;
                }
                if(!self::isPassable($feet) or $feet === 8 or $feet === 9 or $feet === 10 or $feet === 11){
                        return false;
                }
                return self::isPassable($head);
        }

        /**
		 * @param int $id
		 *
		 * @return bool
		 */
        private static function isSolid($id){
                $block = \pocketmine\block\Block::get($id);
                return $block->isSolid();
        }

        /**
		 * @param int $id
		 *
		 * @return bool
		 */
        private static function isPassable($id){
                if($id === 0){
                        return true;
                }
                $block = \pocketmine\block\Block::get($id);
                return !$block->isSolid();
        }

        /**
		 * Monster::isDarkEnoughToSpawn addr 0x005284a0 - block light
		 * lower than a random 0-31 draw, raw brightness under 8
		 * (sky light darkened during thunder).
		 *
		 * @param Level $level
		 * @param int    $x
		 * @param int    $y
		 * @param int    $z
		 *
		 * @return bool
		 */
        private function isDarkEnoughToSpawn(Level $level, $x, $y, $z){
                $blockLight = $level->getBlockLightAt($x, $y, $z);
                if($blockLight > mt_rand(0, 31)){
                        return false;
                }

                // raw brightness = max(blockLight, skyLight - skyDarken).
                // Level::getFullLight() has a TODO and does NOT darken sky
                // light by time of day, so the 0.14 skyDarken table is
                // applied here instead.
                $sky = $level->getBlockSkyLightAt($x, $y, $z);
                $raw = max($blockLight, $sky - self::getSkyDarken($level));
                if($raw > 8){
                        return false;
                }
                return true;
        }

        /**
		 * Dimension sky darkening (0 at day, 11 at full night, linear
		 * over the 1500-tick sunrise/sunset ramps).
		 *
		 * @param Level $level
		 *
		 * @return int
		 */
        public static function getSkyDarken(Level $level){
                // Dimension::getOldSkyDarken(float) addr 0x00616298:
                //   f = clamp(0.5 - 2*cos(timeOfDay * 2pi), 0, 1)
                //   darken = (1 - (1-lightning*0.3125)(1-fog*0.38125)(1-f)) * 11
                // There is no weather engine here (fog/lightning 0), so
                // darken = f * 11.  timeOfDay = t/24000 - 0.25, i.e. noon
                // maps to 0 (bright, darken 0) and midnight to 0.5 (darken
                // 11); the value is subtracted from sky light.
                $t = ($level->getTime() % 24000) / 24000 - 0.25;
                $f = 0.5 - 2 * cos($t * 2 * M_PI);
                $f = max(0.0, min(1.0, $f));
                return (int) ($f * 11);
        }

        /**
		 * @param Level $level
		 *
		 * @return bool true when monsters may spawn (night/thunder)
		 */
        public static function isNightTime(Level $level){
                $time = $level->getTime() % 24000;
                return $time >= 13000 and $time < 23000;
        }

        /**
		 * MobFactory::CreateMob addr 0x00444b9c - creates the entity in
		 * the level at the position (the EntityType switch maps to the
		 * PocketMine registry).
		 *
		 * @param string $entityClass
		 * @param Level  $level
		 * @param float  $x
		 * @param float  $y
		 * @param float  $z
		 * @param bool   $nightly monsters flagged as nightly despawn in daylight
		 *
		 * @return Entity|null
		 */
        public function createMob($entityClass, Level $level, $x, $y, $z, $nightly = false){
                try{
                        $chunk = $level->getChunk((int) floor($x) >> 4, (int) floor($z) >> 4, true);
                        $nbt = new CompoundTag();
                        $nbt->Pos = new ListTag("Pos", [
                                new DoubleTag("", $x),
                                new DoubleTag("", $y),
                                new DoubleTag("", $z)
                        ]);
                        $nbt->Motion = new ListTag("Motion", [
                                new DoubleTag("", 0),
                                new DoubleTag("", 0),
                                new DoubleTag("", 0)
                        ]);
                        $nbt->Rotation = new ListTag("Rotation", [
                                new FloatTag("", 0),
                                new FloatTag("", 0)
                        ]);

                        // the entity registry keys on the class short name
                        $shortName = substr($entityClass, strrpos($entityClass, "\\") + 1);
                        $entity = Entity::createEntity($shortName, $chunk, $nbt);
                        if($entity === null){
                                return null;
                        }
                        /*
                         * Last line of defense against void spawns: whatever
                         * the ring/herd code decided, never keep a land mob
                         * that has no solid floor under its feet (an empty
                         * on-demand-created chunk would let it fall through
                         * the whole world). Water animals keep their liquid
                         * checks from isSpawnPositionOk.
                         */
                        if(!$entity instanceof WaterAnimal){
                                $fx = (int) floor($x);
                                $fy = (int) floor($y);
                                $fz = (int) floor($z);
                                $floor = \pocketmine\block\Block::get($level->getBlockIdAt($fx, $fy - 1, $fz));
                                $feet = \pocketmine\block\Block::get($level->getBlockIdAt($fx, $fy, $fz));
                                if(!$floor->isSolid() or $feet->isSolid()){
                                        $entity->close();
                                        return null;
                                }
                        }
                        if($entity instanceof Monster){
                                $entity->setNightly($nightly);
                        }
                        if($entity instanceof Creature){
                                $entity->spawnToAll();
                        }
                        return $entity;
                }catch(\Throwable $e){
                        return null;
                }
        }

        /**
		 * MobFactory::postProcessSpawnMobs addr 0x00545b38 - initial
		 * animal herds when a chunk is populated (the biome's animal
		 * list, spawn chance ~0.1 per group).
		 *
		 * @param Level  $level
		 * @param int    $chunkX
		 * @param int    $chunkZ
		 */
        public function postProcessSpawnMobs(Level $level, $chunkX, $chunkZ){
                $server = $level->getServer();
                if(!$server->mobsSpawningEnabled or !$server->getProperty("spawn-animals", true)){
                        return;
                }

                $biomeId = $level->getChunk($chunkX, $chunkZ, true)->getBiomeId(8, 8);

                // ocean biomes spawn the water list, everything else animals
                $waterList = $this->getSpawnList($biomeId, self::CATEGORY_WATER);
                $category = count($waterList) > 0 ? self::CATEGORY_WATER : self::CATEGORY_ANIMAL;
                $list = $this->getSpawnList($biomeId, $category);
                if(count($list) === 0){
                        return;
                }

                // while (rand < biome spawn chance): one group per pass (0.1)
                $groups = 0;
                while(mt_rand() / mt_getrandmax() < 0.1 and $groups < 3){
                        $groups++;

                        $data = $this->pickWeighted($list);
                        $count = $data[2] + mt_rand(0, $data[3] - $data[2]);

                        $x = ($chunkX << 4) + mt_rand(0, 15);
                        $z = ($chunkZ << 4) + mt_rand(0, 15);

                        for($i = 0; $i < $count; $i++){
                                $spawnX = $x;
                                $spawnZ = $z;
                                $spawnY = null;

                                // up to 5 position attempts, jitter within the chunk
                                for($attempt = 0; $attempt < 5; $attempt++){
                                        if($category === self::CATEGORY_WATER){
                                                $spawnY = $this->findWaterSpawnY($level, $spawnX, $spawnZ);
                                        }else{
                                                $spawnY = $level->getHighestBlockAt($spawnX, $spawnZ) + 1;
                                        }
                                        if($spawnY !== null and self::isSpawnPositionOk($data[1], $level, $spawnX, $spawnY, $spawnZ)){
                                                break;
                                        }
                                        $spawnX = ($chunkX << 4) + mt_rand(0, 4) - mt_rand(0, 4);
                                        $spawnZ = ($chunkZ << 4) + mt_rand(0, 4) - mt_rand(0, 4);
                                        $spawnX = max($chunkX << 4, min(($chunkX << 4) + 15, $spawnX));
                                        $spawnZ = max($chunkZ << 4, min(($chunkZ << 4) + 15, $spawnZ));
                                        $spawnY = null;
                                }

                                if($spawnY !== null and self::isSpawnPositionOk($data[1], $level, $spawnX, $spawnY, $spawnZ)){
                                        $this->createMob($data[1], $level, $spawnX + 0.5, $spawnY, $spawnZ + 0.5, false);
                                }
                        }
                }
        }

        /**
		 * @param Level $level
		 * @param int   $x
		 * @param int   $z
		 *
		 * @return int|null
		 */
        private function findWaterSpawnY(Level $level, $x, $z){
                $top = $level->getHighestBlockAt($x, $z);
                for($y = $top; $y > 0; $y--){
                        $id = $level->getBlockIdAt($x, $y, $z);
                        if($id === 8 or $id === 9){
                                return $y;
                        }
                }
                return null;
        }

        /**
		 * Weighted pick over a {weight, class, min, max} list.
		 *
		 * @param array $list
		 *
		 * @return array
		 */
        private function pickWeighted(array $list){
                $total = 0;
                foreach($list as $entry){
                        $total += $entry[0];
                }
                $roll = mt_rand(0, max(0, $total - 1));
                foreach($list as $entry){
                        $roll -= $entry[0];
                        if($roll < 0){
                                return $entry;
                        }
                }
                return $list[count($list) - 1];
        }
}
