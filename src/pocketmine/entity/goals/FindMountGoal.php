<?php

/*
 * FindMountGoal - PHP port of the MCPE 0.14.3 FindMountGoal (a mob
 * looking for something to ride; the chicken jockey's mount search).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 019:
 *   FindMountGoal::canUse()             addr 0x00577a78
 *   FindMountGoal::canContinueToUse()   addr 0x0052bf00
 *   FindMountGoal::start()              addr 0x004fe444 (empty)
 *   FindMountGoal::tick()               addr 0x00538388
 *   FindMountGoal::stop()               addr 0x004fe448 (empty)
 *   ctor(Mob&)                          addr (Zombie::postInit 0x0052e490,
 *                                      radius 16.0, flags 3)
 *
 * A mob with an attack target that is not riding anything and carries
 * the jockey flag (Zombie+0xd28, set at spawn for ~15% of baby zombies)
 * looks for the nearest rideable mob within 16 blocks
 * (Entity::canAddRider(this) == true), walks to it every 4-10 ticks and
 * mounts it once close (mob->rideEntity(target), vtable +0x68).
 *
 * Zombie::postInit registers this goal at priority 1 for loaded
 * zombies.  The engine's Zombie registration does not include it, so
 * the goal also works standalone on any creature.
 *
 * Engine deviations:
 *   - there is no jockey flag on the engine's Zombie; babies
 *     (AgableMob::getAge() < 0) are used as the stand-in gate.
 *   - Entity::canAddRider does not exist in the engine: the rideable
 *     candidates are the classic mounts - cows, pigs and chickens
 *     (EntityType 0x100 Mob search in the binary).
 *   - mounting uses Entity::setLinked(1, mount) (SetEntityLinkPacket
 *     riding link); the client positions the rider on the mount, the
 *     engine keeps the server-side rider position on the mount.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Chicken;
use pocketmine\entity\Cow;
use pocketmine\entity\Pig;

class FindMountGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float mount search radius (FindMountGoal+0x20, 16.0) */
	private $radius;
	/** @var Creature|null the chosen mount (FindMountGoal+0xc) */
	private $mount = null;
	/** @var int approach timer (FindMountGoal+0x24) */
	private $checkTimer = 0;

	public function __construct(Creature $mob, $radius = 16.0){
		$this->mob = $mob;
		$this->radius = (float) $radius;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK); // flags 3
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->mob->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * @return bool
	 */
	private function isRiding(){
		return method_exists($this->mob, "getLinkedEntity") and $this->mob->getLinkedEntity() !== null;
	}

	/**
	 * Nearest rideable mount inside the search radius (the binary
	 * searches EntityType 0x100 with Entity::canAddRider(this)).
	 *
	 * @return Creature|null
	 */
	private function findMount(){
		$best = null;
		$bestDistSq = PHP_INT_MAX;
		$radiusSq = $this->radius * $this->radius;
		foreach($this->mob->getLevel()->getEntities() as $entity){
			if($entity === $this->mob or !$entity->isAlive() or $entity->closed){
				continue;
			}
			if(!$entity instanceof Chicken and !$entity instanceof Cow and !$entity instanceof Pig){
				continue;
			}
			$distSq = $entity->distanceSquared($this->mob);
			if($distSq > $radiusSq){
				continue;
			}
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}
		return $best;
	}

	public function canUse(){
		// binary gates: attack target set, not riding yet, jockey flag
		if($this->mob->getTarget() === null){
			return false;
		}
		if($this->isRiding()){
			return false; // Entity::isRiding == 0
		}
		if($this->mob->getAge() >= 0){
			return false; // no jockey flag - babies only (see header)
		}

		$mount = $this->findMount();
		if($mount === null){
			return false;
		}
		if($mount === $this->mount){
			return true;
		}
		$this->mount = $mount;

		$this->checkTimer = $this->randBoundedInt(7) + 4;
		// PathNavigation::moveTo(mount, 1.0)
		return $this->mob->getNavigation()->moveTo($mount->x, $mount->y, $mount->z, 1.0);
	}

	public function canContinueToUse(){
		// addr 0x0052bf00: mount alive, still not riding, mount still
		// accepts us as rider
		$mount = $this->mount;
		if($mount === null or !$mount->isAlive() or $mount->closed){
			return false;
		}
		return !$this->isRiding();
	}

	public function tick(){
		$mount = $this->mount;
		if($mount === null or !$mount->isAlive() or $mount->closed){
			return;
		}

		$mob = $this->mob;
		$mob->getLookControl()->setLookAtEntity($mount, 30.0, 30.0);

		// mount once close enough:
		// (mount->width + 2 + mob->width * 2)^2
		$reach = $mount->width + 2.0 + $mob->width + $mob->width;
		if($mob->distanceSquared($mount) < $reach * $reach){
			// Entity::rideEntity(target) - engine: riding link
			$mob->getNavigation()->stop();
			$mob->setLinked(1, $mount);
			return;
		}

		$this->checkTimer--;
		if($this->checkTimer > 0){
			return;
		}
		$this->checkTimer = $this->randBoundedInt(7) + 4;
		$mob->getNavigation()->moveTo($mount->x, $mount->y, $mount->z, 1.0);
	}
}
