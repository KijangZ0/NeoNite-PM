<?php

/*
 * MakeLoveGoal - PHP port of the MCPE 0.14.3 MakeLoveGoal (villager
 * pairing and breeding; Java 1.8 EntityAIMate with the MCPE village
 * auto-breeding gate).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 020:
 *   MakeLoveGoal::canUse()             addr 0x004df294
 *   MakeLoveGoal::canContinueToUse()   addr 0x004d9eb0
 *   MakeLoveGoal::start()              addr 0x0049e2b8
 *   MakeLoveGoal::tick()               addr 0x004d58c0
 *   MakeLoveGoal::stop()               addr 0x004a775c
 *   MakeLoveGoal::_breed(Villager&)    addr 0x004d5838
 *   MakeLoveGoal ctor(Villager&)       addr 0x004d5808  (flags 3)
 *
 * Unlike the Java EntityAIMate (both animals must already be in love
 * from being fed), the MCPE 0.14 villagers pair up on their own: every
 * ~500 ticks an adult villager that is not already paired checks
 * Village::checkNeedMoreVillagers, picks the nearest willing adult
 * villager within 8/3/8 blocks, makes both fall in love
 * (Villager::setInLove) and walks to the partner.  After the 300 tick
 * approach timer the pair breeds when within 1.5 blocks (distanceSq
 * <= 2.25), both parents get a 6000 tick cooldown
 * (AgableMob::setAge) and a baby villager (age -24000) is spawned.
 *
 * Engine deviations (no Village registry, no villager inventory):
 *   - Village::checkNeedMoreVillagers is approximated by "fewer than
 *     8 villagers within 32 blocks".
 *   - Villager::isWillingToBreed has no engine equivalent; any adult
 *     villager is an eligible partner (age == 0, not paired, not
 *     playing).
 *   - lovePartnerId (Villager+0xd18) is kept as a plain partner
 *     reference inside the goal.
 *   - Villager::isChasing/setChasing (Villager+0xd2c) is tracked as
 *     the dynamic entity property "aiChasing", shared with PlayGoal.
 *   - the baby is created via Entity::createEntity instead of
 *     AgableMob::createChild (vtable +0x3a8).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\Villager;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Server;

class MakeLoveGoal extends Goal{

	/** @var Creature */
	private $villager;
	/** @var Creature|null Villager::lovePartnerId (Villager+0xd18) */
	private $partner = null;
	/** @var int approach timer, start() sets 300 (MakeLoveGoal+0xc) */
	private $timer = 0;

	public function __construct(Creature $villager){
		$this->villager = $villager;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK); // ctor addr 0x004d5808
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->villager->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * Villager::isChasing (Villager+0xd2c).
	 *
	 * @param Creature $villager
	 *
	 * @return bool
	 */
	private function isChasing(Creature $villager){
		return isset($villager->aiChasing) and $villager->aiChasing;
	}

	/**
	 * Villager::setChasing (addr 0x00542ffc region).
	 *
	 * @param Creature $villager
	 * @param bool     $chasing
	 */
	private function setChasing(Creature $villager, $chasing){
		$villager->aiChasing = (bool) $chasing;
	}

	/**
	 * Village::checkNeedMoreVillagers approximation.
	 *
	 * @param float $radius
	 *
	 * @return int
	 */
	private function countNearbyVillagers($radius){
		$count = 0;
		$radiusSq = $radius * $radius;
		foreach($this->villager->getLevel()->getEntities() as $entity){
			if($entity instanceof Villager and $entity->isAlive() and $entity->distanceSquared($this->villager) < $radiusSq){
				$count++;
			}
		}
		return $count;
	}

	public function canUse(){
		$villager = $this->villager;

		// binary gate: (!isInLove || isChasing) && !isBaby && rand % 500 == 0
		if($villager->isInLove() and !$this->isChasing($villager)){
			return false;
		}
		if($villager->getAge() < 0){
			return false; // baby villagers never breed
		}
		if($this->randBoundedInt(500) !== 0){
			return false;
		}
		if($this->countNearbyVillagers(32.0) >= 8){
			return false;
		}

		// nearest free adult villager inside AABB grow(8, 3, 8)
		$best = null;
		$bestDistSq = PHP_INT_MAX;
		foreach($villager->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Villager or $entity === $villager or !$entity->isAlive()){
				continue;
			}
			if($this->isChasing($entity) or $entity->isInLove()){
				continue; // already playing or already paired
			}
			if($entity->getAge() !== 0){
				continue; // baby or on breeding cooldown
			}
			$dx = $entity->x - $villager->x;
			$dy = $entity->y - $villager->y;
			$dz = $entity->z - $villager->z;
			if(abs($dx) > 8.0 or abs($dy) > 3.0 or abs($dz) > 8.0){
				continue;
			}
			$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		if($best === null){
			return false;
		}

		// PathNavigation::moveTo(mate, 0.6) validation (0x3f19999a)
		if(!$villager->getNavigation()->moveTo($best->x, $best->y, $best->z, 0.6)){
			return false;
		}

		// pair up: both fall in love, the initiator becomes "chasing"
		$this->partner = $best;
		$villager->setInLove(true);
		$this->setChasing($villager, true);
		$best->setInLove(true);
		$this->setChasing($best, false);
		return true;
	}

	public function canContinueToUse(){
		if($this->timer < 0){
			return false;
		}
		$villager = $this->villager;
		if($villager->getAge() !== 0 or !$villager->isInLove()){
			return false;
		}
		$partner = $this->partner;
		if($partner === null or !$partner->isAlive() or $partner->closed){
			return false;
		}
		if($villager->distanceSquared($partner) <= 2.25){
			return true;
		}
		// keep a path towards the partner (Path::endsInXZ check in the
		// binary is approximated by re-pathing once the path is done)
		$navigation = $villager->getNavigation();
		if($navigation->isDone()){
			return $navigation->moveTo($partner->x, $partner->y, $partner->z, 0.6);
		}
		return true;
	}

	public function start(){
		$this->timer = 300; // addr 0x0049e2b8
	}

	public function tick(){
		$this->timer--;
		$villager = $this->villager;
		$partner = $this->partner;

		if($partner !== null and $partner->isAlive() and !$partner->closed){
			$villager->getLookControl()->setLookAtEntity($partner, 10.0, 30.0);

			// breed once the timer runs out while together
			if($this->timer === 0 and $partner->isInLove() and $villager->distanceSquared($partner) <= 2.25){
				$this->breed();
			}
		}

		// love hearts roughly every 35 ticks (rand % 35 == 0)
		if($this->randBoundedInt(35) === 0){
			$this->broadcastHearts($villager);
		}
	}

	public function stop(){
		// addr 0x004a775c: partner->setInLove(0) + lovePartnerId = -1
		$partner = $this->partner;
		if($partner !== null and $partner->isAlive()){
			$partner->setInLove(false);
		}
		$this->villager->setInLove(false);
		$this->setChasing($this->villager, false);
		$this->partner = null;
		$this->timer = 0;
	}

	/**
	 * MakeLoveGoal::_breed (addr 0x004d5838).
	 */
	private function breed(){
		$villager = $this->villager;
		$partner = $this->partner;

		$villager->setAge(6000);
		if($partner !== null and $partner->isAlive()){
			$partner->setAge(6000);
			$partner->setInLove(false);
		}
		$villager->setInLove(false);

		$baby = $this->spawnBaby();
		if($baby !== null){
			$baby->setAge(-24000); // AgableMob::setAge(baby, -24000)
			$baby->spawnToAll();
			$this->broadcastHearts($baby);
		}

		$this->partner = null;
	}

	/**
	 * AgableMob::createChild (vtable +0x3a8) - spawns a baby villager
	 * between the two parents.
	 *
	 * @return Villager|null
	 */
	private function spawnBaby(){
		$villager = $this->villager;
		$level = $villager->getLevel();
		$partner = $this->partner;
		$x = $villager->x;
		$z = $villager->z;
		$y = $villager->y;
		if($partner !== null){
			$x = ($x + $partner->x) / 2.0;
			$y = ($y + $partner->y) / 2.0;
			$z = ($z + $partner->z) / 2.0;
		}

		$chunk = $level->getChunk((int) floor($x) >> 4, (int) floor($z) >> 4);
		if($chunk === null){
			return null;
		}

		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $x),
				new DoubleTag("", $y),
				new DoubleTag("", $z)
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", 0.0),
				new DoubleTag("", 0.0),
				new DoubleTag("", 0.0)
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $villager->yaw),
				new FloatTag("", $villager->pitch)
			])
		]);

		$baby = Entity::createEntity("Villager", $chunk, $nbt);
		if($baby !== null and !$baby->isAlive()){
			return null;
		}
		return $baby;
	}

	/**
	 * Level::broadcastEntityEvent(entity, 0x15) - the heart particles.
	 *
	 * @param Entity $entity
	 */
	private function broadcastHearts(Entity $entity){
		$pk = new EntityEventPacket();
		$pk->eid = $entity->getId();
		$pk->event = 21; // 0x15 - villager love hearts (no named constant in this fork)
		Server::broadcastPacket($entity->getViewers(), $pk);
	}
}
