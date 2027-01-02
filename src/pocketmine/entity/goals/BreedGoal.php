<?php

/*
 * BreedGoal - PHP port of the MCPE 0.14.3 BreedGoal (EntityAIMate).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   BreedGoal::canUse()              addr 0x004db3fc
 *   BreedGoal::canContinueToUse()    addr 0x004db304
 *   BreedGoal::tick()                addr 0x004dec20
 *   BreedGoal::_breed()              addr 0x004de848
 *   BreedGoal::_createOffspring()    addr 0x004d49bc
 *   BreedGoal::_moveToFreePartner()  addr 0x004d6990
 *   BreedGoal::stop()                addr 0x004a40e8
 *   ctor(Animal&, float)             addr 0x004d4f6c  (flags MOVE|LOOK)
 *
 * Mob registrations (decompiled ctors): BreedGoal(mob, 1.0f) at priority
 * 3 for Cow/Sheep/Pig/Chicken/Mooshroom, 7 for Wolf, 9 for Ocelot, 2 for
 * Rabbit (the float argument register was not recovered by Ghidra, the
 * Java 1.8 EntityAIMate(this, 1.0D) value is used by all mob ports).
 *
 * Two animals in love pair up (the partner must be reachable by a path
 * that ends at it), walk to each other and after 60 ticks within 3
 * blocks spawn a baby of the parents' class with age -24000; both
 * parents get a 6000 tick breed cooldown, reset love and 7 heart
 * particles. Deviations: MCPE spawns 1-7 experience orbs (no
 * ExperienceOrb entity exists in this engine, skipped) and sheep color
 * genetics are simplified to one of the parents' colors.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Ageable;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\level\particle\HeartParticle;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;

class BreedGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var Creature|null */
	private $partner = null;
	/** @var int */
	private $spawnDelay = 0;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 */
	public function __construct(Creature $mob, $speed){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function canUse(){
		if(!$this->mob->isInLove()){
			return false;
		}

		$partner = $this->moveToFreePartner();

		if($partner !== $this->partner){
			$this->partner = $partner;
		}

		return $partner !== null;
	}

	/**
	 * BreedGoal::_moveToFreePartner - scans a grow(8, 8, 8) box around the
	 * mob for the closest same-type mateable animal that a path ending at
	 * the animal can be computed to. The computed path is left active on
	 * the navigation, exactly like the listing does.
	 *
	 * @return Creature|null
	 */
	private function moveToFreePartner(){
		$best = null;
		$bestDistSq = 3.4028235e38;
		$nav = $this->mob->getNavigation();
		$myClass = get_class($this->mob);

		foreach($this->mob->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Creature or $entity === $this->mob){
				continue;
			}
			if(get_class($entity) !== $myClass){
				continue; // Animal::canMateWith: same species only
			}
			if(!$this->canMateWith($entity)){
				continue;
			}
			if($entity->closed or !$entity->isAlive()){
				continue;
			}

			$dx = $entity->x - $this->mob->x;
			$dy = $entity->y - $this->mob->y;
			$dz = $entity->z - $this->mob->z;
			if(abs($dx) > 8.0 or abs($dy) > 8.0 or abs($dz) > 8.0){
				continue; // AABB grow(8, 8, 8) search box
			}

			$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
			if($distSq >= $bestDistSq){
				continue;
			}

			if(!$nav->moveTo($entity->x, $entity->y, $entity->z, $this->speed)){
				continue; // no path to the partner
			}
			if(!$this->pathEndsAt($entity->x, $entity->z)){
				continue; // Path::endsInXZ(partner pos) check
			}

			$best = $entity;
			$bestDistSq = $distSq;
		}

		return $best;
	}

	/**
	 * Animal::canMateWith(Animal&) - same species and both in love.
	 *
	 * @param Creature $entity
	 *
	 * @return bool
	 */
	private function canMateWith(Creature $entity){
		if(method_exists($this->mob, "canMateWith")){
			return (bool) $this->mob->canMateWith($entity);
		}
		return $this->mob->isInLove() and $entity->isInLove();
	}

	/**
	 * @param float $x
	 * @param float $z
	 *
	 * @return bool true when the current navigation path ends at the position
	 */
	private function pathEndsAt($x, $z){
		$path = $this->mob->getNavigation()->getPath();
		if(count($path) === 0){
			return false;
		}
		$last = $path[count($path) - 1];
		$dx = $last->x - $x;
		$dz = $last->z - $z;
		return $dx * $dx + $dz * $dz < 2.25;
	}

	public function canContinueToUse(){
		$partner = $this->partner;
		if($partner === null or $partner->closed or !$partner->isAlive()){
			return false;
		}
		if(!$partner->isInLove() or $this->spawnDelay >= 60){
			return false;
		}

		$distSq = $this->mob->distanceSquared($partner);
		if($distSq <= 9.0){
			return true;
		}

		// a valid path to the partner must exist (or be creatable)
		if($this->pathEndsAt($partner->x, $partner->z)){
			return true;
		}

		if(!$this->mob->getNavigation()->moveTo($partner->x, $partner->y, $partner->z, $this->speed)){
			return false;
		}

		return $this->pathEndsAt($partner->x, $partner->z);
	}

	public function stop(){
		$this->partner = null;
		$this->spawnDelay = 0;
	}

	public function tick(){
		$partner = $this->partner;
		if($partner === null or $partner->closed or !$partner->isAlive()){
			return;
		}

		$this->mob->getLookControl()->setLookAtEntity($partner, 10.0, 10.0);
		$this->mob->getNavigation()->moveTo($partner->x, $partner->y, $partner->z, $this->speed);

		$this->spawnDelay = $this->spawnDelay + 1;

		if($this->spawnDelay === 60){
			$distance = $this->mob->distance($partner);
			if($distance <= 3.0){
				$this->breed();
			}
		}
	}

	/**
	 * BreedGoal::_breed - spawn the baby, reset both parents' love,
	 * hand out the heart particles.
	 */
	private function breed(){
		$baby = $this->createOffspring();

		$this->mob->setInLove(false); // Animal::resetLove
		$partner = $this->partner;
		if($partner !== null){
			$partner->setInLove(false);
		}

		if($baby === null){
			return;
		}

		$level = $this->mob->getLevel();
		for($i = 0; $i < 7; $i++){
			$level->addParticle(new HeartParticle(new Vector3(
				$this->mob->x + (mt_rand(0, 1000) / 1000 - 0.5) * 2.0,
				$this->mob->y + 0.5 + mt_rand(0, 1000) / 1000,
				$this->mob->z + (mt_rand(0, 1000) / 1000 - 0.5) * 2.0
			)));
		}
	}

	/**
	 * BreedGoal::_createOffspring - create a baby of the mob's own class
	 * at the mob's position. Both parents get age 6000 (breed cooldown),
	 * the child starts at age -24000 and is persistent.
	 *
	 * @return Creature|null
	 */
	private function createOffspring(){
		$mob = $this->mob;
		$partner = $this->partner;
		if($partner === null){
			return null;
		}

		$level = $mob->getLevel();
		$chunk = $level->getChunk((int) floor($mob->x) >> 4, (int) floor($mob->z) >> 4, true);
		if($chunk === null){
			return null;
		}

		$nbt = new CompoundTag();
		$nbt->Pos = new ListTag("Pos", [
			new DoubleTag("", $mob->x),
			new DoubleTag("", $mob->y),
			new DoubleTag("", $mob->z)
		]);
		$nbt->Motion = new ListTag("Motion", [
			new DoubleTag("", 0.0),
			new DoubleTag("", 0.0),
			new DoubleTag("", 0.0)
		]);
		$nbt->Rotation = new ListTag("Rotation", [
			new FloatTag("", $mob->yaw),
			new FloatTag("", $mob->pitch)
		]);

		// sheep color genetics, simplified: the lamb takes a parent's color
		if(method_exists($mob, "getColor") and method_exists($partner, "getColor") and method_exists($mob, "setColor")){
			$nbt->Color = new ByteTag("Color", mt_rand(0, 1) === 0 ? $mob->getColor() : $partner->getColor());
		}

		$class = get_class($mob);
		if(!is_a($class, Entity::class, true)){
			return null;
		}

		/** @var Entity $baby */
		$baby = new $class($chunk, $nbt);

		if($baby instanceof Creature){
			$mob->setAge(6000);
			$partner->setAge(6000);
			$baby->setAge(-24000);
		}

		if($baby instanceof Ageable){
			$baby->setDataFlag(Ageable::DATA_AGEABLE_FLAGS, Ageable::DATA_FLAG_BABY, true);
		}

		$baby->setPersistent();
		$baby->spawnToAll();

		return $baby;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "breed";
	}
}
