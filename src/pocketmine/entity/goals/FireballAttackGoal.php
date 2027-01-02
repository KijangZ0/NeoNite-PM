<?php

/*
 * FireballAttackGoal - the ranged attack of the fire mobs.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   Ghast::newServerAiStep (addr 0x00538b38 region) shoots
 *     LargeFireball(mob, direction) aimed at
 *     (targetY + targetHeight * 0.25) - (ghastY + eye), straight
 *     line, no spread, explosion power 1, and plays the 1007 cry on
 *     the charge-up plus the 1008 shot sound.
 *   Blaze::performRangedAttack (addr 0x005556c8 region) shoots
 *     SmallFireball(mob, direction) where each direction component
 *     picks up a gaussian spread of sqrt(distance) * 0.5 first,
 *     plays the 1009 shot sound, and aims at the target's head with
 *     the blaze's own half-height subtracted.
 *
 * Extends RangedAttackGoal (same MOVE|LOOK flags, same approach/
 * hold-position logic) and only replaces the projectile: Ghasts
 * shoot LargeFireball, Blazes SmallFireball, everyone else keeps the
 * arrow.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Blaze;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\entity\Ghast;
use pocketmine\entity\LargeFireball;
use pocketmine\entity\SmallFireball;
use pocketmine\level\sound\BlazeShootSound;
use pocketmine\level\sound\GhastShootSound;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;

class FireballAttackGoal extends RangedAttackGoal{

	/**
	 * @param Creature $mob
	 * @param float    $moveSpeed
	 * @param int      $attackIntervalMin
	 * @param int      $attackIntervalMax
	 * @param float    $maxAttackDistance
	 */
	public function __construct(Creature $mob, $moveSpeed, $attackIntervalMin, $attackIntervalMax, $maxAttackDistance){
		parent::__construct($mob, $moveSpeed, $attackIntervalMin, $attackIntervalMax, $maxAttackDistance);
	}

	/**
	 * The fireball shot - EntityLargeFireball speed is the normalized
	 * direction (a straight 1-block-per-tick line), the blaze adds the
	 * gaussian spread to the direction before normalizing it.
	 *
	 * @param Creature|Entity $target
	 * @param float           $distFactor
	 */
	protected function shootTarget($target, $distFactor){
		$mob = $this->mob;

		$dx = $target->x - $mob->x;
		$dy = ($target->y + $target->height * 0.5) - ($mob->y + $mob->height * 0.5);
		$dz = $target->z - $mob->z;
		$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($dist < 0.0001){
			return;
		}

		if($mob instanceof Ghast){
			//straight shot at the target's lower third
			$motionX = $dx / $dist;
			$motionY = $dy / $dist;
			$motionZ = $dz / $dist;
			$type = LargeFireball::NETWORK_ID; //85
		}else{
			//Blaze: gaussian spread of sqrt(distance) * 0.5 per component
			$spread = sqrt($dist) * 0.5;
			$motionX = $dx + $this->gauss() * $spread;
			$motionY = $dy + $this->gauss() * $spread;
			$motionZ = $dz + $this->gauss() * $spread;
			$len = sqrt($motionX * $motionX + $motionY * $motionY + $motionZ * $motionZ);
			if($len < 0.0001){
				return;
			}
			$motionX /= $len;
			$motionY /= $len;
			$motionZ /= $len;
			$type = SmallFireball::NETWORK_ID; //94
		}

		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $mob->x),
				new DoubleTag("", $mob->y + $mob->height * 0.5),
				new DoubleTag("", $mob->z)
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", $motionX),
				new DoubleTag("", $motionY),
				new DoubleTag("", $motionZ)
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $mob->yaw),
				new FloatTag("", $mob->pitch)
			]),
		]);

		$fireball = Entity::createEntity($type, $mob->chunk, $nbt, $mob);
		if($fireball !== null){
			$fireball->spawnToAll();
		}

		//1008 ghast / 1009 blaze shot sound at the shooter's position
		$mob->getLevel()->addSound($mob instanceof Ghast
			? new GhastShootSound(new Vector3($mob->x, $mob->y + $mob->height * 0.5, $mob->z))
			: new BlazeShootSound(new Vector3($mob->x, $mob->y + $mob->height * 0.5, $mob->z)));
	}

	/**
	 * Random::nextGaussian approximation, the same uniform mix the
	 * arrow inaccuracy uses.
	 *
	 * @return float
	 */
	private function gauss(){
		return (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 1.1547;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "fireball_attack";
	}
}
