<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\entity;

use pocketmine\level\Level;
use pocketmine\math\Vector3;

/**
 * Monster - MCPE 0.14.3 Monster.cpp port pieces:
 *   Monster::_getWalkTargetValue(BlockPos const&)  addr 0x00528728
 *   Monster::isDarkEnoughToSpawn()                 addr 0x005284a0
 *   Monster::setNightly (mSpawnedByNight flag)
 *   Monster::shouldDespawn - despawn in daylight (addr 0x005287e4)
 */
abstract class Monster extends Creature{

        /** @var bool Monster::mSpawnedByNight (SpawnedByNight tag) */
        protected $nightly = false;

        public function setNightly($nightly = true){
                $this->nightly = (bool) $nightly;
        }

        /**
	 * @return bool
	 */
        public function isNightly(){
                return $this->nightly;
        }

        /**
	 * Monster::_getWalkTargetValue (addr 0x00528728): 0.5 - brightness.
	 *
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 *
	 * @return float
	 */
        public function getWalkTargetValue($x, $y, $z){
                // 0.5 - brightness, with the time-of-day sky darkening
                $level = $this->getLevel();
                $blockLight = $level->getBlockLightAt($x, $y, $z);
                $sky = $level->getBlockSkyLightAt($x, $y, $z);
                $raw = max($blockLight, $sky - MobFactory::getSkyDarken($level));
                return 0.5 - $raw / 15.0;
        }

        /**
	 * Monster::shouldDespawn (addr 0x005287e4): despawn when the
	 * position is bright (raw brightness > 8) or at day when spawned
	 * by the nightly spawner.
	 *
	 * @return bool
	 */
        public function shouldDespawnInDaylight(){
                $level = $this->getLevel();
                $x = (int) floor($this->x);
                $y = (int) floor($this->y);
                $z = (int) floor($this->z);
                // raw brightness with time-of-day sky darkening
                // (Level::getFullLight() never darkens sky light by time)
                $blockLight = $level->getBlockLightAt($x, $y, $z);
                $sky = $level->getBlockSkyLightAt($x, $y, $z);
                $raw = max($blockLight, $sky - MobFactory::getSkyDarken($level));
                if($raw > 8){
                        return true;
                }
                if($this->nightly){
                        $time = $level->getTime() % 24000;
                        if($time < 13000){
                                return true;
                        }
                }
                return $this->removeWhenFarAway();
        }

        public function saveNBT(){
                parent::saveNBT();
                $this->namedtag->SpawnedByNight = new \pocketmine\nbt\tag\ByteTag("SpawnedByNight", $this->nightly ? 1 : 0);
        }

        public function initEntity(){
                if(isset($this->namedtag->SpawnedByNight)){
                        $this->nightly = (bool) $this->namedtag["SpawnedByNight"];
                }
                parent::initEntity();
        }

        /**
	 * Monster::isDarkEnoughToSpawn (addr 0x005284a0) - block light
	 * check used by the spawner (block light <= rand(0..31), raw
	 * brightness under 8).
	 *
	 * @return bool
	 */
        public function isDarkEnoughToSpawn(){
                $level = $this->getLevel();
                $x = (int) floor($this->x);
                $y = (int) floor($this->y);
                $z = (int) floor($this->z);
                $blockLight = $level->getBlockLightAt($x, $y, $z);
                if($blockLight > mt_rand(0, 31)){
                        return false;
                }
                $sky = $level->getBlockSkyLightAt($x, $y, $z);
                $raw = max($blockLight, $sky - MobFactory::getSkyDarken($level));
                return $raw <= 8;
        }
}
