<?php

/*
 * WitchThrowPotionGoal - the witch's ranged attack.
 *
 * The base RangedAttackGoal spawns an Arrow (the skeleton's shot); the
 * witch overrides the shot with a ThrownPotion (Java 1.8
 * EntityWitch.attackEntityWithRangedAttack: EntityPotion with
 * ItemPotion -> splash potion, velocity 0.75, "reduced" inaccuracy 6).
 *
 * Potion choice (Java EntityWitch.EQUIPPED_DROP_CHANCES era): mostly
 * instant-harming; sometimes poison/slow when the target is close.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\item\Potion;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\ShortTag;

class WitchThrowPotionGoal extends RangedAttackGoal{

	/**
	 * Witch::performRangedAttack (addr 0x00535b60) equivalent - spawns
	 * a splash potion instead of an arrow.
	 *
	 * Era-exact potion choice, straight from the 0.14.3 decompile:
	 *   horizontal dist < 8 and the target has no slowness -> SLOWNESS
	 *   target health < 8 or already poisoned -> WEAKNESS 25% when the
	 *     horizontal dist <= 3 and the target has no weakness, else HARMING
	 *   otherwise (healthy, far target) -> POISON
	 *   (default HARMING)
	 * A drinking witch never throws (isUsingItem guard).
	 *
	 * @param Creature|Player $target
	 * @param float           $distFactor clamped distance factor
	 */
	protected function shootTarget($target, $distFactor){
		$mob = $this->mob;

		if(method_exists($mob, "isDrinkingPotion") and $mob->isDrinkingPotion()){
			return; //Witch::performRangedAttack's isUsingItem guard
		}

		$dx = $target->x - $mob->x;
		$dz = $target->z - $mob->z;
		$dy = ($target->y + $target->height / 3.0) - ($mob->y + $mob->getEyeHeight());
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		$horizontal = sqrt($dx * $dx + $dz * $dz); //vanilla measures the choice distance horizontally
		if($len < 0.0001){
			return;
		}

		// Java 1.8 EntityWitch throws at 0.75 with inaccuracy 6
		$inaccuracy = 6;
		$velocity = 0.75;
		$gauss = function(){
			return (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 1.1547;
		};

		$motionX = ($dx / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;
		$motionY = ($dy / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;
		$motionZ = ($dz / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;

		$potionId = Potion::HARMING;
		$slowed = method_exists($target, "hasEffect") and $target->hasEffect(Effect::SLOWNESS);
		if($horizontal < 8.0 and !$slowed){
			$potionId = Potion::SLOWNESS;
		}elseif($target->getHealth() < 8 or (method_exists($target, "hasEffect") and $target->hasEffect(Effect::POISON))){
			$weak = method_exists($target, "hasEffect") and $target->hasEffect(Effect::WEAKNESS);
			if($horizontal <= 3.0 and !$weak and mt_rand(0, 99) < 25){
				$potionId = Potion::WEAKNESS;
			}
		}else{
			$potionId = Potion::POISON;
		}

		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $mob->x),
				new DoubleTag("", $mob->y + $mob->getEyeHeight()),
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
			"PotionId" => new ShortTag("PotionId", $potionId),
		]);

		$potion = Entity::createEntity("ThrownPotion", $mob->chunk, $nbt, $mob);
		if($potion !== null){
			$potion->spawnToAll();
		}

		//hold the splash being thrown (Java swaps the held item in for the attack)
		if(method_exists($mob, "setHeldPotion")){
			$mob->setHeldPotion($potionId, true);
		}

		//Witch::performRangedAttack tail: broadcastEntityEvent 0x1e
		//(inside the Witch - hasSpawned is protected)
		if(method_exists($mob, "broadcastThrowPotionEvent")){
			$mob->broadcastThrowPotionEvent();
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "witch_ranged_attack";
	}
}
